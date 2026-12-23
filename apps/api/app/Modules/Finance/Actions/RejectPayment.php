<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Commerce\Actions\OrderPayments;
use App\Modules\Events\Actions\EventMoney;
use App\Modules\Finance\Dues\Actions\SettleDues;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\Models\Payment;
use App\Modules\Governance\Models\AuditLog;
use Illuminate\Support\Facades\DB;

class RejectPayment
{
    use ProcessesPayment;

    public function handle(User $verifier, Payment $payment, string $reason): Payment
    {
        return DB::transaction(function () use ($verifier, $payment, $reason) {
            [$invoice, $payment] = $this->lockPending($verifier, $payment);

            $before = $payment->attributesToArray();
            $payment->update([
                'status' => PaymentStatus::Rejected, 'verified_by' => $verifier->id,
                'verified_at' => now(), 'rejection_reason' => $reason,
            ]);
            AuditLog::record($verifier, 'payment.rejected', $payment, $invoice->organization_id, $before);
            app(SettleDues::class)->rejected($invoice);
            app(OrderPayments::class)->rejected($invoice);
            app(EventMoney::class)->rejected($invoice);

            return $payment;
        });
    }
}
