<?php

namespace App\Modules\Commerce\Actions;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Models\AuditLog;

/** Akibat verifikasi atau penolakan pembayaran pada pesanan. Dipanggil di dalam transaksi Finance. */
class OrderPayments
{
    public function __construct(private readonly Holds $holds) {}

    /** Lunas: stok berkurang permanen. */
    public function verified(Invoice $invoice, User $verifier): void
    {
        if ($invoice->purpose !== InvoicePurpose::Order) {
            return;
        }
        $order = Order::query()->lockForUpdate()->findOrFail($invoice->reference_id);
        $this->holds->adjust($order, stock: -1, reserved: -1);
        $before = $order->attributesToArray();
        $order->update(['status' => 'dibayar', 'paid_at' => now()]);
        AuditLog::record($verifier, 'order.paid', $order, $order->seller_organization_id, $before);
    }

    /** Bukti ditolak setelah batas bayar: stok langsung dilepas. */
    public function rejected(Invoice $invoice): void
    {
        if ($invoice->purpose === InvoicePurpose::Order) {
            $this->holds->release($invoice->reference_id);
        }
    }
}
