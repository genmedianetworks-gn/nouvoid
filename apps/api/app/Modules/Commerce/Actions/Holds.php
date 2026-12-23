<?php

namespace App\Modules\Commerce\Actions;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Events\Actions\Tickets;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Models\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * Tahanan stok. Urutan kunci sama di semua jalur: invoice, pesanan, lalu varian menurut id.
 */
class Holds
{
    /**
     * Membatalkan pesanan yang lewat batas bayar tanpa bukti yang sedang menunggu.
     * Bukti yang diunggah tepat waktu menahan stok sampai bendahara memutuskan.
     */
    public function release(int $orderId): bool
    {
        return DB::transaction(function () use ($orderId) {
            $invoiceId = Order::query()->whereKey($orderId)->value('invoice_id');
            $invoice = Invoice::query()->lockForUpdate()->find($invoiceId);
            $order = Order::query()->lockForUpdate()->find($orderId);
            if ($order === null || $invoice === null || $order->status !== 'menunggu_bayar'
                || $order->hold_expires_at->isFuture() || $invoice->hasPendingPayment() || ! $invoice->status->isOpen()) {
                return false;
            }

            $before = $invoice->attributesToArray();
            $invoice->update(['status' => InvoiceStatus::Expired]);
            AuditLog::record(null, 'invoice.expired', $invoice, $invoice->organization_id, $before);
            $this->cancel($order, 'Batas bayar lewat.', null);

            return true;
        });
    }

    /** Panggil di dalam transaksi dengan invoice dan pesanan terkunci, pesanan belum dibayar. */
    public function cancel(Order $order, string $reason, ?User $actor): void
    {
        $this->adjust($order, stock: 0, reserved: -1);
        $before = $order->attributesToArray();
        $order->update(['status' => 'batal', 'cancel_reason' => $reason, 'cancelled_by' => $actor?->id]);
        AuditLog::record($actor, 'order.cancelled', $order, $order->seller_organization_id, $before);
    }

    /**
     * Menggeser stok dan tahanan sebesar jumlah pesanan dikali faktor. Hanya produk stok.
     * Panggil di dalam transaksi dengan pesanan terkunci.
     */
    public function adjust(Order $order, int $stock, int $reserved): void
    {
        $quantities = $order->items()->pluck('quantity', 'product_variant_id');
        $variants = ProductVariant::query()->whereIn('id', $quantities->keys())->orderBy('id')->lockForUpdate()->with('product')->get();
        foreach ($variants as $variant) {
            if ($variant->product->mode !== 'stok') {
                continue;
            }
            $variant->update([
                'stock' => $variant->stock + $stock * $quantities[$variant->id],
                'reserved' => $variant->reserved + $reserved * $quantities[$variant->id],
            ]);
        }
    }

    /** @param  list<int>  $variantIds */
    public function releaseForVariants(array $variantIds): int
    {
        // Stok yang sama juga bisa ditahan paket tiket yang lewat batas bayar.
        app(Tickets::class)->releaseExpiredForVariants($variantIds);

        return $this->releaseEach(Order::query()->whereIn('id', OrderItem::query()->whereIn('product_variant_id', $variantIds)->select('order_id')));
    }

    public function releaseAll(): int
    {
        return $this->releaseEach(Order::query());
    }

    private function releaseEach($query): int
    {
        return $query->where('status', 'menunggu_bayar')->where('hold_expires_at', '<=', now())->orderBy('id')->pluck('id')
            ->filter(fn (int $id) => $this->release($id))->count();
    }
}
