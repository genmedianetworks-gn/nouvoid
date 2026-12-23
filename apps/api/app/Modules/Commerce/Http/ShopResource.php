<?php

namespace App\Modules\Commerce\Http;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\OrderRefund;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\Shipment;
use App\Modules\Commerce\Models\ShippingRate;
use App\Modules\Commerce\ShopAccess;
use App\Modules\Content\MediaStorage;
use App\Modules\Content\Models\Media;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\Http\FinanceResource;
use App\Modules\Finance\InvoiceAccess;
use Carbon\CarbonInterface;

/** Satu bentuk jawaban toko. */
class ShopResource
{
    public function __construct(
        private readonly ShopAccess $access,
        private readonly MediaStorage $media,
        private readonly FinanceResource $finance,
        private readonly InvoiceAccess $invoices,
    ) {}

    public static function time(?CarbonInterface $time): ?string
    {
        return $time?->copy()->setTimezone('Asia/Jakarta')->toIso8601String();
    }

    public function product(Product $product, ?User $user): array
    {
        $staff = $this->access->canSell($user, $product->organization);
        $preorderOpen = $product->mode !== 'preorder' || $product->preorder_closes_at->isFuture();
        $variants = $product->variants->filter(fn (ProductVariant $v) => $staff || $v->is_active)->values();

        return [
            'id' => $product->id,
            'name' => $product->name,
            'description' => $product->description,
            'organization' => ['id' => $product->organization->id, 'name' => $product->organization->name, 'type' => $product->organization->type->value],
            'mode' => $product->mode,
            'preorder_closes_at' => self::time($product->preorder_closes_at),
            'preorder_open' => $preorderOpen,
            'visibility' => $product->visibility,
            'status' => $product->status,
            'base_price' => $product->base_price,
            'can_order' => $product->status === 'aktif' && $preorderOpen && $user !== null && $this->access->canBuy($user)
                && $this->access->isOpenShop($product->organization) && $this->access->audienceAllows($user, $product),
            'photos' => Media::query()->where('owner_type', Product::KIND)->where('owner_id', $product->id)->orderBy('sort_order')
                ->get()->map(fn (Media $media) => $this->media->shape($media))->all(),
            'variants' => $variants->map(fn (ProductVariant $v) => $this->variant($product, $v, $staff))->all(),
        ] + ($staff ? [
            'preorder_quota' => $product->preorder_quota,
            'size_surcharges' => (object) $product->size_surcharges,
            'long_sleeve_surcharge' => $product->long_sleeve_surcharge,
        ] : []);
    }

    public function variant(Product $product, ProductVariant $variant, bool $staff): array
    {
        return [
            'id' => $variant->id, 'sku' => $variant->sku, 'size' => $variant->size, 'sleeve' => $variant->sleeve,
            'color' => $variant->color, 'price' => $product->base_price + $variant->price_delta, 'price_delta' => $variant->price_delta,
            // Pre-order tidak memakai stok.
            'available' => $product->mode === 'stok' ? $variant->stock - $variant->reserved : null,
        ] + ($staff ? ['stock' => $variant->stock, 'reserved' => $variant->reserved, 'is_active' => $variant->is_active] : []);
    }

    public function rate(ShippingRate $rate): array
    {
        return ['id' => $rate->id, 'name' => $rate->name, 'fee' => $rate->fee, 'is_pickup' => $rate->is_pickup, 'is_active' => $rate->is_active];
    }

    public function shipment(Shipment $shipment): array
    {
        return [
            'id' => $shipment->id, 'courier' => $shipment->courier, 'tracking_number' => $shipment->tracking_number,
            'status' => $shipment->status, 'shipped_on' => $shipment->shipped_on?->toDateString(),
            'received_on' => $shipment->received_on?->toDateString(),
        ];
    }

    public function refund(OrderRefund $refund, User $user): array
    {
        return [
            'id' => $refund->id, 'order_id' => $refund->order_id, 'order_number' => $refund->order->number,
            'amount' => $refund->amount, 'cause' => $refund->cause, 'status' => $refund->status,
            'refunded_on' => $refund->refunded_on?->toDateString(), 'bank_reference' => $refund->bank_reference,
        ];
    }

    /** Hanya dipanggil setelah canViewOrder lolos; memuat alamat. */
    public function order(Order $order, User $user): array
    {
        $buyer = $this->access->isBuyer($user, $order);
        $staff = $this->access->canFulfil($user, $order->seller);
        $invoice = $order->invoice;
        $pending = $invoice->payments->contains(fn ($p) => $p->status === PaymentStatus::Pending);
        $verifies = $this->invoices->isVerifier($user, $invoice);

        return [
            'id' => $order->id, 'number' => $order->number, 'status' => $order->status,
            'seller' => ['id' => $order->seller->id, 'name' => $order->seller->name, 'type' => $order->seller->type->value],
            'subtotal' => $order->subtotal, 'shipping_fee' => $order->shipping_fee, 'shipping_name' => $order->shipping_name,
            'is_pickup' => $order->is_pickup, 'tax_amount' => $order->tax_amount, 'total' => $order->total,
            'recipient' => ['name' => $order->recipient_name, 'phone' => $order->recipient_phone, 'address' => $order->address],
            'created_at' => self::time($order->created_at), 'hold_expires_at' => self::time($order->hold_expires_at),
            'paid_at' => self::time($order->paid_at), 'completed_at' => self::time($order->completed_at),
            'cancel_reason' => $order->cancel_reason,
            'items' => $order->items->map(fn (OrderItem $item) => $item->only([
                'product_id', 'product_name', 'sku', 'size', 'sleeve', 'color', 'unit_price', 'quantity', 'line_total',
            ]))->all(),
            'shipments' => $order->shipments->map(fn (Shipment $s) => $this->shipment($s))->all(),
            'refunds' => $order->refunds->map(fn (OrderRefund $r) => $this->refund($r->setRelation('order', $order), $user))->all(),
            // Rekening dan riwayat pembayaran hanya untuk pihak tagihan itu.
            'invoice' => $buyer || $verifies ? $this->finance->detail($invoice, $user) : ['id' => $invoice->id, 'number' => $invoice->number, 'status' => $invoice->status->value],
            'actions' => [
                'pay' => $buyer && $invoice->isPayable() && ! $pending,
                'cancel' => $buyer && $order->status === 'menunggu_bayar' && ! $pending,
                'late_payment' => $buyer && $order->status === 'batal' && $invoice->status->value !== 'lunas' && ! $pending,
                'confirm_late' => $order->status === 'batal' && ! $invoice->status->isOpen() && $pending && $verifies && ! $buyer,
                'process' => $staff && $order->status === 'dibayar',
                'add_shipment' => $staff && in_array($order->status, ['diproses', 'dikirim'], true),
                'complete' => ($staff || $buyer) && $order->status === 'dikirim',
                'cancel_by_seller' => $staff && in_array($order->status, ['dibayar', 'diproses'], true),
            ],
        ];
    }
}
