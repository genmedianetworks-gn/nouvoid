<?php

namespace App\Modules\Events;

use App\Modules\Events\Models\Event;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\CashIncome;
use App\Modules\Finance\Models\CashReceipt;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\LedgerEntry;
use Illuminate\Support\Collection;

/** Angka event selalu dihitung dari buku kas kas event; tidak ada angka yang diketik ulang. */
class ReportBuilder
{
    public function __construct(private readonly Ledger $ledger) {}

    /** @return Collection<int, LedgerEntry> */
    private function entries(Event $event): Collection
    {
        $account = $event->cash()->first();

        return $account ? $account->entries()->orderBy('id')->get() : collect();
    }

    /**
     * Jumlah bersih per jenis asal; entri pembalik mengurangi asalnya.
     *
     * @return Collection<int, array{entry: LedgerEntry, net: int}>
     */
    private function netted(Collection $entries): Collection
    {
        $reversed = $entries->where('kind', 'pembalik')->groupBy('reverses_entry_id')->map->sum('amount');

        return $entries->where('kind', '!=', 'pembalik')
            ->map(fn (LedgerEntry $e) => ['entry' => $e, 'net' => $e->amount - (int) ($reversed[$e->id] ?? 0)])->values();
    }

    /** Rencana dibandingkan realisasi per kategori, tanpa membedakan huruf besar kecil. */
    public function budget(Event $event): array
    {
        $actual = $this->netted($this->entries($event))->filter(fn (array $row) => $row['entry']->kind === 'pengeluaran')
            ->groupBy(fn (array $row) => mb_strtolower($row['entry']->category))
            ->map(fn (Collection $rows) => ['category' => $rows->first()['entry']->category, 'actual' => $rows->sum('net')]);
        $lines = $event->budgetLines()->get();
        $planned = $lines->map(fn ($line) => [
            'id' => $line->id, 'category' => $line->category, 'note' => $line->note, 'planned' => $line->planned_amount,
            'actual' => $actual[mb_strtolower($line->category)]['actual'] ?? 0, 'outside_plan' => false,
        ]);
        $outside = $actual->except($lines->map(fn ($line) => mb_strtolower($line->category))->all())
            ->filter(fn (array $row) => $row['actual'] !== 0)
            ->map(fn (array $row) => [
                'id' => null, 'category' => $row['category'], 'note' => null, 'planned' => 0,
                'actual' => $row['actual'], 'outside_plan' => true,
            ]);

        return $planned->concat($outside->values())->values()->all();
    }

    /** Subsidi internal dipisah dari pemasukan: uang pindah kas bukan pendapatan. */
    public function summary(Event $event): array
    {
        $rows = $this->netted($this->entries($event));
        $sum = fn (string $kind, string $direction) => (int) $rows
            ->filter(fn (array $r) => $r['entry']->kind === $kind && $r['entry']->direction === $direction)->sum('net');
        $account = $event->cash()->first();

        return [
            'income' => $sum('pemasukan', 'masuk'),
            'subsidy' => $sum('transfer', 'masuk'),
            'expense' => $sum('pengeluaran', 'keluar'),
            'balance' => $account ? $this->ledger->balance($account) : 0,
        ];
    }

    public function lastEntryId(Event $event): int
    {
        return (int) $this->entries($event)->max('id');
    }

    /** Isi laporan lengkap; disimpan apa adanya saat terbit. */
    public function build(Event $event): array
    {
        $rows = $this->netted($this->entries($event));
        $incomeRows = $rows->filter(fn (array $r) => $r['entry']->kind === 'pemasukan');
        $expenseRows = $rows->filter(fn (array $r) => $r['entry']->kind === 'pengeluaran');
        $incomes = CashIncome::query()->whereIn('id', $incomeRows->map(fn (array $r) => $r['entry']->cash_income_id))->get()->keyBy('id');
        $expenses = Expense::query()->whereIn('id', $expenseRows->map(fn (array $r) => $r['entry']->expense_id))->get()->keyBy('id');
        $incomeReceipts = CashReceipt::query()->whereIn('cash_income_id', $incomes->keys())->pluck('cash_income_id')->flip();
        $expenseReceipts = CashReceipt::query()->whereIn('expense_id', $expenses->keys())->pluck('expense_id')->flip();
        $present = $event->registrations()->where('status', '!=', 'batal')->get();
        $attended = $present->where('status', 'hadir');
        $organization = $event->organization;

        return [
            'event' => [
                'title' => $event->title, 'type' => $event->type, 'location' => $event->location,
                'starts_at' => $event->starts_at->setTimezone('Asia/Jakarta')->toIso8601String(),
                'ends_at' => $event->ends_at->setTimezone('Asia/Jakarta')->toIso8601String(),
                'status' => $event->status, 'cancel_reason' => $event->cancel_reason,
                'organization' => ['id' => $organization->id, 'name' => $organization->name, 'type' => $organization->type->value],
            ],
            'summary' => $this->summary($event),
            'budget' => $this->budget($event),
            'incomes' => $incomeRows->map(function (array $r) use ($incomes, $incomeReceipts) {
                $income = $incomes[$r['entry']->cash_income_id];

                return [
                    'category' => $income->category, 'amount' => $income->amount, 'net_amount' => $r['net'],
                    'date' => $income->received_on->toDateString(), 'donor_name' => $income->donor_name,
                    'description' => $income->description, 'has_receipt' => $incomeReceipts->has($income->id),
                ];
            })->values()->all(),
            'expenses' => $expenseRows->map(function (array $r) use ($expenses, $expenseReceipts) {
                $expense = $expenses[$r['entry']->expense_id];

                return [
                    'category' => $expense->category, 'amount' => $expense->amount, 'net_amount' => $r['net'],
                    'date' => $r['entry']->entry_date->toDateString(), 'recipient_name' => $expense->recipient_name,
                    'description' => $expense->description, 'has_receipt' => $expenseReceipts->has($expense->id),
                ];
            })->values()->all(),
            'attendance' => ['registered' => $present->count(), 'attended' => $attended->count()],
            'attendees' => $attended->pluck('display_name')->values()->all(),
            'last_entry_id' => $this->lastEntryId($event),
        ];
    }

    /** Versi publik: tanpa nama peserta, uraian bebas, dan nama lengkap penerima atau pemberi uang. */
    public function publicView(array $snapshot): array
    {
        $initials = fn (?string $name) => $name === null ? null : implode(' ', array_map(
            fn (string $w) => mb_strtoupper(mb_substr($w, 0, 1)).'.', preg_split('/\s+/', trim($name))));
        unset($snapshot['attendees'], $snapshot['last_entry_id']);
        $snapshot['budget'] = array_map(fn (array $line) => ['note' => null] + $line, $snapshot['budget']);
        $snapshot['incomes'] = array_map(function (array $row) use ($initials) {
            unset($row['description']);

            return ['donor_name' => $initials($row['donor_name'])] + $row;
        }, $snapshot['incomes']);
        $snapshot['expenses'] = array_map(function (array $row) use ($initials) {
            unset($row['description']);

            return ['recipient_name' => $initials($row['recipient_name'])] + $row;
        }, $snapshot['expenses']);
        $snapshot['event']['cancel_reason'] = null;

        return $snapshot;
    }
}
