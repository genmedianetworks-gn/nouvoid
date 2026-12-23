<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\CashIncome;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Uang masuk tanpa tagihan ke kas event. Tercatat langsung; koreksinya lewat entri pembalik. */
class RecordIncome
{
    use Idempotent;

    public function __construct(private readonly Ledger $ledger) {}

    public function handle(User $user, FinancialAccount $account, array $data, string $key): CashIncome
    {
        try {
            return DB::transaction(function () use ($user, $account, $data, $key) {
                $this->ledger->lock($account->id);
                $fingerprint = $this->fingerprint($data + ['account' => $account->id]);
                $existing = CashIncome::query()->where('created_by', $user->id)->where('idempotency_key', $key)->first();
                if ($this->replay($existing, $fingerprint)) {
                    return $existing;
                }

                $reference = $data['bank_reference'] ?? null;
                // Transfer yang sudah melunasi tagihan tidak boleh dihitung lagi sebagai donasi.
                if ($reference !== null && DB::table('payments')->where('status', 'terverifikasi')
                    ->whereRaw("upper(regexp_replace(bank_reference, '\\s', '', 'g')) = upper(regexp_replace(?, '\\s', '', 'g'))", [$reference])->exists()) {
                    throw new DomainError('bank_reference_used', 'Referensi bank ini sudah dipakai.', 409);
                }

                $income = CashIncome::query()->create($data + [
                    'organization_id' => $account->organization_id, 'financial_account_id' => $account->id,
                    'created_by' => $user->id, 'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
                ]);
                AuditLog::record($user, 'income.recorded', $income, $account->organization_id);
                $this->ledger->post([
                    'financial_account_id' => $account->id, 'entry_date' => $data['received_on'], 'direction' => 'masuk',
                    'amount' => $data['amount'], 'kind' => 'pemasukan', 'category' => $data['category'],
                    'description' => $data['description'], 'cash_income_id' => $income->id,
                ], $user);

                return $income;
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainError('bank_reference_used', 'Referensi bank ini sudah dipakai.', 409);
        }
    }
}
