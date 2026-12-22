<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\Models\Payment;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Stage 2B akan mencatat ledger di transaksi ini, sebesar payment.amount termasuk lebih bayar. */
class VerifyPayment
{
    use ProcessesPayment;

    public function handle(User $verifier, Payment $payment, ?string $bankReference = null): Payment
    {
        try {
            return DB::transaction(function () use ($verifier, $payment, $bankReference) {
                [$invoice, $payment] = $this->lockPending($verifier, $payment);
                if (! $invoice->status->isOpen()) {
                    throw new DomainError('invoice_not_payable', 'Tagihan ini sudah tidak terbuka.', 409);
                }

                $applied = min($payment->amount, $invoice->outstanding());
                $before = $payment->attributesToArray();
                $payment->update([
                    'status' => PaymentStatus::Verified, 'verified_by' => $verifier->id, 'verified_at' => now(),
                    'excess_amount' => $payment->amount - $applied,
                    'bank_reference' => $bankReference ?? $payment->bank_reference,
                ]);
                AuditLog::record($verifier, 'payment.verified', $payment, $invoice->organization_id, $before);

                $before = $invoice->attributesToArray();
                $paid = $invoice->paid_amount + $applied;
                $invoice->update([
                    'paid_amount' => $paid,
                    'status' => $paid === $invoice->amount ? InvoiceStatus::Paid : InvoiceStatus::Partial,
                ]);
                AuditLog::record($verifier, 'invoice.paid', $invoice, $invoice->organization_id, $before);

                return $payment;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new DomainError('bank_reference_used', 'Referensi bank ini sudah dipakai pembayaran lain.', 409);
        }
    }
}
