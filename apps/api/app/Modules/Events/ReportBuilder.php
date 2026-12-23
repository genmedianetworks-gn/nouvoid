<?php

namespace App\Modules\Events;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventSurplusTransfer;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Events\Models\SponsorshipPublicProof;
use App\Modules\Events\Models\TicketType;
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
            // Pembayaran adalah uang sponsor dan tiket yang sudah diverifikasi.
            'income' => $sum('pemasukan', 'masuk') + $sum('pembayaran', 'masuk'),
            'subsidy' => $sum('transfer', 'masuk'),
            'expense' => $sum('pengeluaran', 'keluar'),
            'balance' => $account ? $this->ledger->balance($account) : 0,
        ];
    }

    public function lastEntryId(Event $event): int
    {
        // Pemindahan sisa dana terjadi sesudah terbit dan bukan alasan merevisi laporan.
        return (int) $this->entries($event)->where('category', '!=', 'sisa_dana_event')->max('id');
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
        $present = $event->registrations()->whereNotIn('status', ['batal', 'dikembalikan', 'menunggu_bayar'])->get();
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
        ] + array_filter([
            // Baris sponsor dan tiket hanya ada bila event memang punya datanya.
            'sponsors' => $this->sponsors($event),
            'sponsor_goods' => $this->sponsorGoods($event),
            'tickets' => $this->tickets($event),
            'surplus_transfers' => $this->surplusTransfers($event),
        ]);
    }

    /** Dana sponsor yang sudah diverifikasi, dikurangi pengembaliannya. */
    public function sponsors(Event $event): array
    {
        $entries = $this->entries($event);
        $money = $entries->where('kind', 'pembayaran')->whereNotNull('sponsorship_id');
        if ($money->isEmpty()) {
            return [];
        }
        $returned = $entries->where('kind', 'pembalik')->groupBy('reverses_entry_id')->map->sum('amount');
        $proofs = SponsorshipPublicProof::query()->whereIn('payment_id', $money->pluck('payment_id'))->get()->keyBy('payment_id');
        $rows = Sponsorship::query()->with('tier')->whereIn('id', $money->pluck('sponsorship_id'))->orderBy('id')->get()
            ->map(function (Sponsorship $sponsorship) use ($money, $returned, $proofs) {
                $own = $money->where('sponsorship_id', $sponsorship->id)->values();

                return [
                    'name' => $sponsorship->sponsor_name, 'tier' => $sponsorship->tier->name,
                    'amount' => (int) $own->sum(fn (LedgerEntry $e) => $e->amount - (int) ($returned[$e->id] ?? 0)),
                    'returned' => (int) $own->sum(fn (LedgerEntry $e) => (int) ($returned[$e->id] ?? 0)),
                    'payments' => $own->map(fn (LedgerEntry $e) => [
                        'date' => $e->entry_date->toDateString(), 'amount' => $e->amount,
                        'proof_id' => $proofs[$e->payment_id]->id ?? null, 'verified' => true,
                    ])->all(),
                ];
            })->all();

        return ['rows' => $rows, 'total' => (int) array_sum(array_column($rows, 'amount'))];
    }

    /** Barang dan jasa: nilai taksiran, tidak pernah ikut saldo. */
    public function sponsorGoods(Event $event): array
    {
        $rows = Sponsorship::query()->with(['tier', 'receipts'])->where('event_id', $event->id)->where('kind', 'barang_jasa')
            ->where('status', '!=', 'batal')->where('received_amount', '>', 0)->orderBy('id')->get()
            ->map(fn (Sponsorship $s) => [
                'name' => $s->sponsor_name, 'tier' => $s->tier->name, 'value' => $s->received_amount,
                'date' => $s->receipts->max('received_on')?->toDateString(),
            ])->all();

        return $rows === [] ? [] : ['rows' => $rows, 'total' => (int) array_sum(array_column($rows, 'value'))];
    }

    public function tickets(Event $event): array
    {
        $entries = $this->entries($event);
        $money = $entries->where('kind', 'pembayaran')->whereNotNull('registration_id');
        if ($event->mode !== 'berbayar' && $money->isEmpty()) {
            return [];
        }
        $returned = $entries->where('kind', 'pembalik')->groupBy('reverses_entry_id')->map->sum('amount');
        $typeOf = $event->registrations()->whereNotNull('ticket_type_id')->pluck('ticket_type_id', 'id');
        $rows = TicketType::query()->where('event_id', $event->id)->orderBy('id')->get()
            ->map(function (TicketType $type) use ($money, $returned, $typeOf) {
                $own = $money->filter(fn (LedgerEntry $e) => ($typeOf[$e->registration_id] ?? null) === $type->id);
                $back = $own->filter(fn (LedgerEntry $e) => isset($returned[$e->id]));

                return [
                    'name' => $type->name, 'price' => $type->price, 'sold' => $own->count(), 'value' => (int) $own->sum('amount'),
                    'refunded_count' => $back->count(), 'refunded_value' => (int) $back->sum(fn (LedgerEntry $e) => $returned[$e->id]),
                ];
            })->all();
        $total = fn (string $key) => (int) array_sum(array_column($rows, $key));

        return [
            'rows' => $rows, 'sold' => $total('sold'), 'value' => $total('value'),
            'refunded_value' => $total('refunded_value'), 'net' => $total('value') - $total('refunded_value'),
        ];
    }

    public function surplusTransfers(Event $event): array
    {
        return EventSurplusTransfer::query()->where('event_id', $event->id)->orderBy('id')->get()->map(fn (EventSurplusTransfer $row) => [
            'date' => $row->created_at->setTimezone('Asia/Jakarta')->toDateString(),
            'amount' => $row->amount, 'held_amount' => $row->held_amount,
        ])->all();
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
