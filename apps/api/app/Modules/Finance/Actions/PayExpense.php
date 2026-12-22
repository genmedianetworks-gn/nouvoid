<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\ApprovalVoting;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\Expense;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Saldo baru berkurang di sini: dibayar dan tercatat dalam satu transaksi. */
class PayExpense
{
    public function __construct(private readonly Ledger $ledger, private readonly ApprovalVoting $voting) {}

    public function handle(User $user, Expense $expense, ?string $paidOn, ?string $bankReference): Expense
    {
        $this->voting->resolve($expense);

        try {
            return DB::transaction(function () use ($user, $expense, $paidOn, $bankReference) {
                $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
                if ($expense->status !== 'disetujui') {
                    throw new DomainError('not_approved', 'Pengeluaran ini tidak sedang menunggu pembayaran.', 409);
                }
                if ($expense->submitter_is_beneficiary && $expense->submitter_user_id === $user->id) {
                    throw new DomainError('self_payment', 'Penerima manfaat tidak boleh membayar pengajuannya sendiri.', 403);
                }

                return $this->record($user, $expense, $paidOn, $bankReference);
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainError('bank_reference_used', 'Referensi bank ini sudah dipakai.', 409);
        }
    }

    /** Panggil di dalam transaksi, dengan pengeluaran berstatus disetujui. */
    public function record(User $user, Expense $expense, ?string $paidOn, ?string $bankReference): Expense
    {
        $paidOn ??= EffectivePermissions::today();
        $before = $expense->attributesToArray();
        $expense->update(['status' => 'dibayar', 'paid_by' => $user->id, 'paid_at' => now(), 'bank_reference' => $bankReference]);
        AuditLog::record($user, 'expense.paid', $expense, $expense->organization_id, $before);

        $this->ledger->post([
            'financial_account_id' => $expense->financial_account_id, 'entry_date' => $paidOn,
            'direction' => 'keluar', 'amount' => $expense->amount, 'kind' => 'pengeluaran',
            'category' => $expense->category, 'description' => mb_substr($expense->description, 0, 500),
            'expense_id' => $expense->id,
        ], $user);
        $expense->update(['status' => 'tercatat']);

        return $expense;
    }
}
