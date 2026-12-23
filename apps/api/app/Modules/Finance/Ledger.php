<?php

namespace App\Modules\Finance;

use App\Models\User;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Satu-satunya jalan menulis buku kas, dan satu-satunya cara menghitung saldo. */
class Ledger
{
    /** Panggil di dalam transaksi. Kunci beberapa kas selalu dalam urutan id. */
    public function lock(int ...$accountIds): void
    {
        FinancialAccount::query()->whereIn('id', $accountIds)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /** Panggil di dalam transaksi yang sama dengan sebab entrinya. */
    public function post(array $entry, ?User $actor): LedgerEntry
    {
        $account = FinancialAccount::query()->lockForUpdate()->findOrFail($entry['financial_account_id']);

        if ($entry['direction'] === 'keluar' && $entry['amount'] > $this->balance($account)) {
            throw new DomainError('insufficient_balance', 'Saldo kas tidak cukup.', 409);
        }

        $row = LedgerEntry::query()->create($entry + [
            'organization_id' => $account->organization_id, 'created_by' => $actor?->id,
        ]);
        AuditLog::record($actor, $row->kind === 'pembalik' ? 'ledger.reversed' : 'ledger.posted', $row, $row->organization_id);

        return $row;
    }

    public function balance(FinancialAccount $account): int
    {
        return $account->opening_balance + (int) LedgerEntry::query()->where('financial_account_id', $account->id)
            ->sum(DB::raw("case when direction = 'masuk' then amount else -amount end"));
    }

    /**
     * Ringkasan gabungan. Transfer internal dan pembalikannya bukan pendapatan maupun pengeluaran;
     * pembalik lain mengurangi sisi asalnya.
     *
     * @param  list<int>  $organizationIds
     * @return array{balance: int, income: int, expense: int}
     */
    public function summary(array $organizationIds, ?int $accountId = null): array
    {
        $accounts = FinancialAccount::query()->whereIn('organization_id', $organizationIds)
            ->when($accountId, fn ($q) => $q->whereKey($accountId));

        $totals = LedgerEntry::query()->from('ledger_entries as e')
            ->leftJoin('ledger_entries as origin', 'origin.id', '=', 'e.reverses_entry_id')
            ->whereIn('e.financial_account_id', (clone $accounts)->select('id'))
            ->selectRaw("
                coalesce(sum(case when e.direction = 'masuk' then e.amount else -e.amount end), 0) as movement,
                coalesce(sum(case when e.kind in ('pembayaran', 'pemasukan') then e.amount
                    when origin.kind in ('pembayaran', 'pemasukan') then -e.amount else 0 end), 0) as income,
                coalesce(sum(case when e.kind = 'pengeluaran' then e.amount
                    when origin.kind = 'pengeluaran' then -e.amount else 0 end), 0) as expense")
            ->toBase()->first();

        return [
            'balance' => (int) $accounts->sum('opening_balance') + (int) $totals->movement,
            'income' => (int) $totals->income,
            'expense' => (int) $totals->expense,
        ];
    }
}
