<?php

namespace App\Modules\Organization\Reports;

use App\Modules\Events\Models\Event;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\CashReceipt;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\Payment;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Angka dihitung dari buku kas; tidak ada angka yang diketik pengurus. */
class OrgReportBuilder
{
    private const INCOME = ['pembayaran', 'pemasukan'];

    private const LABELS = [
        'registrasi_member' => 'Registrasi anggota', 'perpanjangan' => 'Perpanjangan keanggotaan',
        'registrasi_chapter' => 'Pemasukan dari chapter', 'iuran_tahunan_chapter' => 'Pemasukan dari chapter',
        'langganan_mitra' => 'Langganan mitra', 'layanan_mitra' => 'Layanan mitra', 'pesanan' => 'Penjualan merchandise',
        'sponsor' => 'Sponsor event', 'tiket_event' => 'Tiket event', 'merchandise' => 'Barang paket event',
    ];

    public function build(Organization $organization, string $kind, string $start, string $end): array
    {
        return [
            'organization' => ['id' => $organization->id, 'name' => $organization->name, 'type' => $organization->type->value],
            'period' => ['start' => $start, 'end' => $end],
        ] + match ($kind) {
            'keuangan' => $this->finance($organization, $start, $end),
            'kegiatan' => $this->activities($organization, $start, $end),
            default => $this->board($organization, $start, $end),
        };
    }

    public function changedSince(Organization $organization, int $lastEntryId, string $end): bool
    {
        return LedgerEntry::query()->where('organization_id', $organization->id)
            ->where('id', '>', $lastEntryId)->where('entry_date', '<=', $end)->exists();
    }

    private function finance(Organization $organization, string $start, string $end): array
    {
        $accounts = FinancialAccount::query()->where('organization_id', $organization->id)->orderBy('id')->get();
        $entries = LedgerEntry::query()->whereIn('financial_account_id', $accounts->modelKeys())
            ->where('entry_date', '<=', $end)->orderBy('id')->get()->keyBy('id');
        // Asal pembalik bisa bertanggal setelah periode bila tanggalnya dimundurkan.
        $missing = $entries->pluck('reverses_entry_id')->filter()->diff($entries->keys());
        $origins = $entries->union(LedgerEntry::query()->whereIn('id', $missing)->get()->keyBy('id'));

        $rows = $entries->filter(fn (LedgerEntry $e) => $e->entry_date >= $start)->map(function (LedgerEntry $e) use ($origins) {
            $origin = $e->kind === 'pembalik' ? $origins[$e->reverses_entry_id] : $e;
            $sign = $e->kind === 'pembalik' ? -1 : 1;

            return [
                'entry' => $e, 'origin' => $origin,
                'income' => in_array($origin->kind, self::INCOME, true) ? $sign * $e->amount : 0,
                'expense' => $origin->kind === 'pengeluaran' ? $sign * $e->amount : 0,
            ];
        })->values();

        $movement = fn (Collection $set) => (int) $set->sum(fn (LedgerEntry $e) => $e->direction === 'masuk' ? $e->amount : -$e->amount);
        $perAccount = $accounts->map(function (FinancialAccount $account) use ($entries, $rows, $start, $movement) {
            $own = $entries->where('financial_account_id', $account->id);
            $mine = $rows->filter(fn (array $r) => $r['entry']->financial_account_id === $account->id);

            return [
                'name' => $account->name, 'type' => $account->type,
                'opening' => $account->opening_balance + $movement($own->filter(fn (LedgerEntry $e) => $e->entry_date < $start)),
                'income' => (int) $mine->sum('income'), 'expense' => (int) $mine->sum('expense'),
                'closing' => $account->opening_balance + $movement($own),
            ];
        })->values();
        $shop = $perAccount->where('type', 'merchandise');

        return [
            'summary' => [
                'income' => (int) $rows->sum('income'), 'subsidy' => 0, 'expense' => (int) $rows->sum('expense'),
                'balance' => (int) $perAccount->sum('closing'),
            ],
            'opening_balance' => (int) $perAccount->sum('opening'),
            'income_lines' => $this->incomeLines($rows),
            'expenses' => $this->expenseRows($rows),
            'accounts' => $perAccount->all(),
            // Untung merchandise: penjualan dikurangi biaya, keduanya dari buku kas merchandise.
            'merchandise' => $shop->isEmpty() ? null : [
                'income' => (int) $shop->sum('income'), 'expense' => (int) $shop->sum('expense'),
                'profit' => (int) $shop->sum('income') - (int) $shop->sum('expense'),
            ],
            'last_entry_id' => (int) LedgerEntry::query()->whereIn('financial_account_id', $accounts->modelKeys())->max('id'),
        ] + array_filter([
            // Uang pindah dari kas event ke kas umum: ditampilkan terpisah, bukan pendapatan.
            'event_surplus_transfers' => $rows
                ->filter(fn (array $r) => $r['entry']->category === 'sisa_dana_event' && $r['entry']->direction === 'masuk')
                ->map(fn (array $r) => ['date' => $r['entry']->entry_date->toDateString(), 'description' => $r['entry']->description, 'amount' => $r['entry']->amount])
                ->values()->all(),
        ]);
    }

    /** Uang dari chapter jadi satu baris tanpa rincian apa pun; iuran regional tampil per regional. */
    private function incomeLines(Collection $rows): array
    {
        $rows = $rows->filter(fn (array $r) => $r['income'] !== 0);
        $dues = InvoicePurpose::RegionalMonthlyDue->value;
        $payers = Payment::query()
            ->whereIn('id', $rows->filter(fn (array $r) => $r['origin']->category === $dues)->map(fn (array $r) => $r['origin']->payment_id))
            ->with('invoice.payerOrganization')->get()->mapWithKeys(fn (Payment $p) => [$p->id => $p->invoice->payerOrganization?->name]);

        return $rows->groupBy(function (array $r) use ($dues, $payers) {
            $origin = $r['origin'];
            if ($origin->restricted) {
                return 'Pemasukan dari chapter';
            }
            if ($origin->category === $dues) {
                return 'Iuran bulanan '.($payers[$origin->payment_id] ?? 'regional');
            }

            return self::LABELS[$origin->category] ?? $origin->category;
        })->map(fn (Collection $set, string $label) => ['label' => $label, 'amount' => (int) $set->sum('income')])
            ->filter(fn (array $line) => $line['amount'] !== 0)->values()->all();
    }

    private function expenseRows(Collection $rows): array
    {
        $rows = $rows->filter(fn (array $r) => $r['expense'] !== 0);
        $ids = $rows->map(fn (array $r) => $r['origin']->expense_id);
        $expenses = Expense::query()->whereIn('id', $ids)->get()->keyBy('id');
        $receipts = CashReceipt::query()->whereIn('expense_id', $ids)->pluck('expense_id')->flip();
        // Nama penerima uang hanya inisial: laporan ini terbuka untuk publik.
        $initials = fn (string $name) => implode(' ', array_map(
            fn (string $word) => mb_strtoupper(mb_substr($word, 0, 1)).'.', preg_split('/\s+/', trim($name))));

        return $rows->map(function (array $r) use ($expenses, $receipts, $initials) {
            $expense = $expenses[$r['origin']->expense_id];

            return [
                'date' => $r['entry']->entry_date->toDateString(), 'category' => $expense->category, 'purpose' => $expense->purpose,
                'amount' => $r['expense'], 'recipient' => $initials($expense->recipient_name),
                'has_receipt' => $receipts->has($expense->id), 'reversal' => $r['entry']->kind === 'pembalik',
            ];
        })->values()->all();
    }

    private function activities(Organization $organization, string $start, string $end): array
    {
        $from = Carbon::parse($start, 'Asia/Jakarta')->startOfDay();
        $until = Carbon::parse($end, 'Asia/Jakarta')->endOfDay();

        return ['events' => Event::query()->where('organization_id', $organization->id)->where('status', '!=', 'draf')
            ->whereBetween('starts_at', [$from, $until])->orderBy('starts_at')->orderBy('id')
            ->withCount(['registrations as attended' => fn ($q) => $q->where('status', 'hadir')])->get()
            ->map(fn (Event $event) => [
                'title' => $event->title, 'date' => $event->starts_at->setTimezone('Asia/Jakarta')->toDateString(),
                'status' => $event->status, 'attended' => (int) $event->attended,
            ])->all()];
    }

    private function board(Organization $organization, string $start, string $end): array
    {
        return ['board' => BoardAssignment::query()->where('organization_id', $organization->id)
            ->where('starts_on', '<=', $end)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $start))
            ->with(['position.unit', 'memberProfile'])->orderBy('id')->get()
            ->map(fn (BoardAssignment $a) => [
                'position' => $a->position->name, 'unit' => $a->position->unit?->name, 'name' => $a->memberProfile->full_name,
                'starts_on' => $a->starts_on->toDateString(), 'ends_on' => $a->ends_on?->toDateString(),
            ])->all()];
    }
}
