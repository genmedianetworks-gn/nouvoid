<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\ApprovalVoting;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Pusat dan regional lewat voting; chapter langsung dibayar dan tercatat. */
class SubmitExpense
{
    use Idempotent;

    public function __construct(private readonly ApprovalVoting $voting, private readonly PayExpense $pay) {}

    public function handle(User $user, Organization $organization, array $data, string $key): Expense
    {
        return DB::transaction(function () use ($user, $organization, $data, $key) {
            // Kunci organisasi: kirim ganda antre, dan daftar penyetuju tidak bergeser selagi dibekukan.
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $fingerprint = $this->fingerprint($data + ['organization_id' => $organization->id]);
            $existing = Expense::query()->where('submitter_user_id', $user->id)->where('idempotency_key', $key)->first();
            if ($this->replay($existing, $fingerprint)) {
                return $existing;
            }

            $account = FinancialAccount::query()->where('organization_id', $organization->id)
                ->where('status', 'aktif')->find($data['account_id'])
                ?? throw new DomainError('invalid_account', 'Kas tidak ada di organisasi ini atau tidak aktif.');
            $types = match ($data['purpose']) {
                'event' => ['event'],
                'produksi_merchandise' => ['merchandise'],
                default => ['umum', 'internal_chapter'],
            };
            if (! in_array($account->type, $types, true)) {
                throw new DomainError('account_mismatch', 'Kas tidak sesuai tujuan pengeluaran.');
            }

            $direct = $organization->type === OrganizationType::Chapter;
            $expense = Expense::query()->create([
                'organization_id' => $organization->id, 'financial_account_id' => $account->id,
                'purpose' => $data['purpose'], 'category' => $data['category'], 'amount' => $data['amount'],
                'recipient_name' => $data['recipient_name'], 'description' => $data['description'],
                'submitter_user_id' => $user->id, 'submitter_is_beneficiary' => $data['is_beneficiary'],
                'status' => $direct ? 'disetujui' : 'diajukan',
                'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
            ] + ($direct ? [] : $this->voting->terms($data['amount'])));
            AuditLog::record($user, 'expense.submitted', $expense, $organization->id);

            if ($direct) {
                return $this->pay->record($user, $expense, $data['paid_on'] ?? null, $data['bank_reference'] ?? null);
            }
            $this->voting->freeze($expense);

            return $expense;
        });
    }
}
