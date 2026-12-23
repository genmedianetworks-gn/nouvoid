<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Commerce\Actions\OrderPayments;
use App\Modules\Events\Actions\EventMoney;
use App\Modules\Finance\Dues\Actions\SettleDues;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\Payment;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Partners\Actions\Placements;
use App\Modules\Partners\Actions\Subscriptions;
use App\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Verifikasi dan entri buku kas terjadi dalam satu transaksi; gagal satu, batal semua. */
class VerifyPayment
{
    use ProcessesPayment;

    public function handle(User $verifier, Payment $payment, ?string $bankReference = null): Payment
    {
        try {
            return DB::transaction(function () use ($verifier, $payment, $bankReference) {
                [$invoice, $payment] = $this->lockPending($verifier, $payment);
                $money = app(EventMoney::class);
                $late = ! $invoice->status->isOpen();
                if ($late && ! $money->acceptsLate($invoice)) {
                    throw new DomainError('invoice_not_payable', 'Tagihan ini sudah tidak terbuka.', 409);
                }

                $applied = $late ? 0 : min($payment->amount, $invoice->outstanding());
                $before = $payment->attributesToArray();
                $payment->update([
                    'status' => PaymentStatus::Verified, 'verified_by' => $verifier->id, 'verified_at' => now(),
                    'excess_amount' => $payment->amount - $applied,
                    'bank_reference' => $bankReference ?? $payment->bank_reference,
                ]);
                AuditLog::record($verifier, 'payment.verified', $payment, $invoice->organization_id, $before);

                // Seluruh uang yang masuk dicatat, termasuk lebih bayar.
                foreach ($money->ledgerParts($invoice, $payment) as $part) {
                    app(Ledger::class)->post($part + [
                        'financial_account_id' => $invoice->financial_account_id, 'entry_date' => $payment->transferred_on->toDateString(),
                        'direction' => 'masuk', 'kind' => 'pembayaran', 'description' => "Pembayaran {$invoice->number}",
                        'payment_id' => $payment->id,
                        'restricted' => in_array($invoice->purpose, [InvoicePurpose::ChapterRegistration, InvoicePurpose::ChapterAnnualDue], true),
                    ], $verifier);
                }

                if (! $late) {
                    $before = $invoice->attributesToArray();
                    $paid = $invoice->paid_amount + $applied;
                    $invoice->update([
                        'paid_amount' => $paid,
                        'status' => $paid === $invoice->amount ? InvoiceStatus::Paid : InvoiceStatus::Partial,
                    ]);
                    AuditLog::record($verifier, 'invoice.paid', $invoice, $invoice->organization_id, $before);
                }

                // Pemulihan iuran ikut transaksi ini: gagal satu, batal semua.
                app(SettleDues::class)->verified($invoice, $verifier);
                app(Subscriptions::class)->activate($invoice, $verifier);
                app(Placements::class)->paid($invoice);
                app(OrderPayments::class)->verified($invoice, $verifier);
                $money->verified($invoice, $payment, $verifier);

                return $payment;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new DomainError('bank_reference_used', 'Referensi bank ini sudah dipakai pembayaran lain.', 409);
        }
    }
}
