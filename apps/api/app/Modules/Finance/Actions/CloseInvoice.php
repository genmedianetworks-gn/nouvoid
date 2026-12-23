<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Batal (layanan server) dan kedaluwarsa (terjadwal). Tagihan yang sudah menerima uang tidak bisa ditutup. */
class CloseInvoice
{
    public function cancel(Invoice $invoice, ?User $actor = null): Invoice
    {
        return $this->close($invoice, InvoiceStatus::Cancelled, $actor)
            ?? throw new DomainError('invoice_not_cancellable', 'Tagihan ini tidak bisa dibatalkan.', 409);
    }

    /**
     * Bukti yang sudah masuk sebelum tenggat menahan kedaluwarsa, sehingga verifikasi
     * yang terlambat tidak merugikan pembayar.
     */
    public function expireOverdue(): int
    {
        // Tagihan pesanan dan tiket ditutup bersama pelepasan tahanannya.
        return Invoice::query()->where('status', InvoiceStatus::Issued)->where('expires_at', '<', now())
            ->whereNotIn('purpose', [InvoicePurpose::Order, InvoicePurpose::Ticket])->get()
            ->filter(fn (Invoice $invoice) => $this->close($invoice, InvoiceStatus::Expired, null) !== null)
            ->count();
    }

    private function close(Invoice $invoice, InvoiceStatus $status, ?User $actor): ?Invoice
    {
        return DB::transaction(function () use ($invoice, $status, $actor) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status !== InvoiceStatus::Issued || $invoice->hasPendingPayment()) {
                return null;
            }

            $before = $invoice->attributesToArray();
            $invoice->update(['status' => $status]);
            $action = $status === InvoiceStatus::Expired ? 'invoice.expired' : 'invoice.cancelled';
            AuditLog::record($actor, $action, $invoice, $invoice->organization_id, $before);

            return $invoice;
        });
    }
}
