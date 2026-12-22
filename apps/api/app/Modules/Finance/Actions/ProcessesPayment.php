<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\InvoiceAccess;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Support\DomainError;

trait ProcessesPayment
{
    public function __construct(private readonly InvoiceAccess $access) {}

    /**
     * Panggil di dalam transaksi. Urutan kunci selalu invoice lalu payment, agar dua
     * pemverifikasi antre dan yang kedua melihat status terbaru.
     *
     * @return array{Invoice, Payment}
     */
    private function lockPending(User $verifier, Payment $payment): array
    {
        $invoice = Invoice::query()->lockForUpdate()->findOrFail($payment->invoice_id);
        $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

        if ($payment->status !== PaymentStatus::Pending) {
            throw new DomainError('payment_already_processed', 'Pembayaran ini sudah diproses.', 409);
        }
        if ($payment->submitted_by === $verifier->id || $this->access->isPayer($verifier, $invoice)) {
            throw new DomainError('self_verification', 'Pembayaran sendiri harus diperiksa orang lain.', 403);
        }

        return [$invoice, $payment];
    }
}
