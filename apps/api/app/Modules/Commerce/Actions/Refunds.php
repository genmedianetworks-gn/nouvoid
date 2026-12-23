<?php

namespace App\Modules\Commerce\Actions;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderRefund;
use App\Modules\Finance\Actions\SubmitPayment;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\InvoiceAccess;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\Payment;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Uang yang harus kembali ke pembeli. Pembayaran terlambat tidak menghidupkan pesanan atau menyentuh stok:
 * uang dicatat masuk, lalu dibalik setelah ditransfer balik.
 */
class Refunds
{
    public function __construct(
        private readonly SubmitPayment $submit,
        private readonly Ledger $ledger,
        private readonly InvoiceAccess $invoices,
    ) {}

    /** @param  array{amount: int, transferred_on: string, bank_reference?: ?string}  $data */
    public function submitLate(User $user, Order $order, UploadedFile $proof, array $data): Payment
    {
        $invoice = $order->invoice;
        if ($order->status !== 'batal' || $invoice->status->value === 'lunas') {
            throw new DomainError('order_not_cancelled', 'Hanya untuk pesanan yang batal sebelum dibayar.', 409);
        }

        return $this->submit->handle($user, $invoice, $proof, $data, late: true);
    }

    /** Bendahara memastikan uang terlambat itu memang masuk. */
    public function confirmLate(User $verifier, Payment $payment, ?string $bankReference): OrderRefund
    {
        return DB::transaction(function () use ($verifier, $payment, $bankReference) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($payment->invoice_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $order = Order::query()->lockForUpdate()->find($invoice->reference_id);
            if ($invoice->purpose->value !== 'pesanan' || $invoice->status->isOpen() || $order?->status !== 'batal') {
                throw new DomainError('not_late_payment', 'Pembayaran ini bukan pembayaran terlambat.', 409);
            }
            if ($payment->status !== PaymentStatus::Pending) {
                throw new DomainError('payment_already_processed', 'Pembayaran ini sudah diproses.', 409);
            }
            if ($payment->submitted_by === $verifier->id || $this->invoices->isPayer($verifier, $invoice)) {
                throw new DomainError('self_verification', 'Pembayaran sendiri harus diperiksa orang lain.', 403);
            }

            $before = $payment->attributesToArray();
            $payment->update([
                'status' => PaymentStatus::Verified, 'verified_by' => $verifier->id, 'verified_at' => now(),
                'excess_amount' => $payment->amount, 'bank_reference' => $bankReference ?? $payment->bank_reference,
            ]);
            AuditLog::record($verifier, 'payment.verified', $payment, $invoice->organization_id, $before);
            $this->ledger->post([
                'financial_account_id' => $invoice->financial_account_id, 'entry_date' => $payment->transferred_on->toDateString(),
                'direction' => 'masuk', 'amount' => $payment->amount, 'kind' => 'pembayaran', 'category' => $invoice->purpose->value,
                'description' => "Pembayaran terlambat {$invoice->number}", 'payment_id' => $payment->id,
            ], $verifier);
            $refund = OrderRefund::query()->create([
                'organization_id' => $order->seller_organization_id, 'order_id' => $order->id, 'payment_id' => $payment->id,
                'amount' => $payment->amount, 'cause' => 'terlambat', 'status' => 'menunggu', 'created_by' => $verifier->id,
            ]);
            AuditLog::record($verifier, 'order.refund_opened', $refund, $order->seller_organization_id);

            return $refund;
        });
    }

    /** Setelah uang ditransfer balik: entri pembalik di kas merchandise. */
    public function record(User $treasurer, OrderRefund $refund, string $bankReference, string $refundedOn): OrderRefund
    {
        return DB::transaction(function () use ($treasurer, $refund, $bankReference, $refundedOn) {
            $refund = OrderRefund::query()->lockForUpdate()->findOrFail($refund->id);
            if ($refund->status !== 'menunggu') {
                throw new DomainError('already_refunded', 'Pengembalian ini sudah dicatat.', 409);
            }
            if ($refund->order->buyer_user_id === $treasurer->id) {
                throw new DomainError('self_verification', 'Pengembalian untuk diri sendiri harus dicatat orang lain.', 403);
            }
            $origin = LedgerEntry::query()->where('payment_id', $refund->payment_id)->where('kind', 'pembayaran')->firstOrFail();

            $before = $refund->attributesToArray();
            $refund->update([
                'status' => 'dikembalikan', 'bank_reference' => $bankReference,
                'refunded_on' => $refundedOn, 'refunded_by' => $treasurer->id,
            ]);
            AuditLog::record($treasurer, 'order.refunded', $refund, $refund->organization_id, $before);
            $this->ledger->post([
                'financial_account_id' => $origin->financial_account_id, 'entry_date' => EffectivePermissions::today(),
                'direction' => 'keluar', 'amount' => $refund->amount, 'kind' => 'pembalik', 'category' => $origin->category,
                'description' => "Pengembalian dana {$refund->order->number}", 'reverses_entry_id' => $origin->id,
                'reason' => $refund->cause === 'terlambat' ? 'Pembayaran terlambat.' : 'Pesanan dibatalkan penjual.',
                'order_refund_id' => $refund->id,
            ], $treasurer);

            return $refund;
        });
    }
}
