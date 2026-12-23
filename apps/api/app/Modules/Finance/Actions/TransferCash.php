<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\Transfer;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Pindah antar kas satu organisasi: dua entri berpasangan, bukan pendapatan. */
class TransferCash
{
    use Idempotent;

    public function __construct(private readonly Ledger $ledger) {}

    public function handle(User $user, Organization $organization, int $from, int $to, int $amount, string $reason, string $key): Transfer
    {
        return DB::transaction(function () use ($user, $organization, $from, $to, $amount, $reason, $key) {
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $fingerprint = $this->fingerprint([
                'organization' => $organization->id, 'from' => $from, 'to' => $to, 'amount' => $amount, 'reason' => $reason,
            ]);
            $existing = Transfer::query()->where('created_by', $user->id)->where('idempotency_key', $key)->first();
            if ($this->replay($existing, $fingerprint)) {
                return $existing;
            }

            $accounts = FinancialAccount::query()->where('organization_id', $organization->id)
                ->where('status', 'aktif')->whereIn('id', [$from, $to])->count();
            if ($from === $to || $accounts !== 2) {
                throw new DomainError('invalid_account', 'Pilih dua kas aktif yang berbeda milik organisasi ini.');
            }
            if (FinancialAccount::query()->whereKey($from)->whereNotNull('event_id')->exists()) {
                throw new DomainError('event_cash_locked', 'Dana kas event hanya untuk pengeluaran event itu.', 409);
            }
            $this->ledger->lock($from, $to);

            $transfer = Transfer::query()->create([
                'organization_id' => $organization->id, 'from_account_id' => $from, 'to_account_id' => $to,
                'amount' => $amount, 'reason' => $reason, 'created_by' => $user->id,
                'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
            ]);
            AuditLog::record($user, 'ledger.transferred', $transfer, $organization->id);

            foreach (['keluar' => $from, 'masuk' => $to] as $direction => $account) {
                $this->ledger->post([
                    'financial_account_id' => $account, 'entry_date' => EffectivePermissions::today(),
                    'direction' => $direction, 'amount' => $amount, 'kind' => 'transfer', 'category' => 'transfer_internal',
                    'description' => $reason, 'transfer_id' => $transfer->id,
                ], $user);
            }

            return $transfer;
        });
    }
}
