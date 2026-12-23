<?php

namespace App\Modules\Commerce\Actions;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\ShippingRate;
use App\Modules\Commerce\ShopAccess;
use App\Modules\Finance\Actions\Idempotent;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Harga, ongkir, dan total selalu dihitung dari data server; client hanya memilih barang. */
class PlaceOrder
{
    use Idempotent;

    public function __construct(
        private readonly ShopAccess $access,
        private readonly Holds $holds,
        private readonly IssueInvoice $invoices,
    ) {}

    /**
     * @param  array{items: list<array{variant_id: int, quantity: int}>, shipping_rate_id: int,
     *     recipient_name: string, recipient_phone: string, address: ?string}  $data
     */
    public function handle(User $user, array $data, string $key): Order
    {
        if (! $this->access->canBuy($user)) {
            throw new DomainError('email_unverified', 'Verifikasi email akun dulu sebelum memesan.', 403);
        }
        $quantities = [];
        foreach ($data['items'] as $item) {
            $quantities[(int) $item['variant_id']] = ($quantities[(int) $item['variant_id']] ?? 0) + (int) $item['quantity'];
        }
        ksort($quantities);
        $fingerprint = $this->fingerprint(['items' => $quantities] + $data);

        // Tahanan yang sudah lewat dilepas dulu, dalam transaksinya sendiri, agar stok tidak bergantung scheduler.
        $this->holds->releaseForVariants(array_keys($quantities));

        return DB::transaction(function () use ($user, $data, $key, $quantities, $fingerprint) {
            // Kunci akun: kirim ganda antre, dan batas pesanan belum bayar tidak bisa diterobos.
            User::query()->lockForUpdate()->findOrFail($user->id);
            $existing = Order::query()->where('buyer_user_id', $user->id)->where('idempotency_key', $key)->first();
            if ($this->replay($existing, $fingerprint)) {
                return $existing;
            }
            if (Order::query()->where('buyer_user_id', $user->id)->where('status', 'menunggu_bayar')->count() >= RuleSetting::int('orders.max_unpaid')) {
                throw new DomainError('too_many_unpaid_orders', 'Selesaikan atau batalkan dulu pesanan yang belum dibayar.', 409);
            }
            if (max($quantities) > RuleSetting::int('orders.max_quantity')) {
                throw new DomainError('quantity_too_large', 'Jumlah per varian melebihi batas sekali pesan.');
            }

            // Urutan kunci: produk lalu varian, masing-masing menurut id.
            $productIds = ProductVariant::query()->whereIn('id', array_keys($quantities))->pluck('product_id')->unique();
            $products = Product::query()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->with('organization')->get()->keyBy('id');
            $variants = ProductVariant::query()->whereIn('id', array_keys($quantities))->orderBy('id')->lockForUpdate()->get();
            if ($variants->count() !== count($quantities)) {
                throw $this->unavailable();
            }
            if ($products->pluck('organization_id')->unique()->count() !== 1) {
                throw new DomainError('mixed_sellers', 'Satu pesanan hanya dari satu organisasi penjual.');
            }
            $seller = $products->first()->organization;

            $lines = [];
            foreach ($variants as $variant) {
                $product = $products[$variant->product_id];
                $quantity = $quantities[$variant->id];
                if (! $variant->is_active || $product->status !== 'aktif' || ! $this->access->isOpenShop($seller)
                    || ! $this->access->audienceAllows($user, $product)) {
                    throw $this->unavailable();
                }
                if ($product->mode === 'stok' && $variant->stock - $variant->reserved < $quantity) {
                    throw new DomainError('out_of_stock', "Stok {$variant->sku} tidak cukup.", 409);
                }
                $unit = $product->base_price + $variant->price_delta;
                $lines[] = [
                    'product_id' => $product->id, 'product_variant_id' => $variant->id, 'product_name' => $product->name,
                    'sku' => $variant->sku, 'size' => $variant->size, 'sleeve' => $variant->sleeve, 'color' => $variant->color,
                    'unit_price' => $unit, 'quantity' => $quantity, 'line_total' => $unit * $quantity,
                ];
            }
            foreach ($products as $product) {
                $this->assertPreorder($product, array_sum(array_column(
                    array_filter($lines, fn (array $line) => $line['product_id'] === $product->id), 'quantity')));
            }

            $rate = ShippingRate::query()->where('organization_id', $seller->id)->where('is_active', true)->find($data['shipping_rate_id'])
                ?? throw new DomainError('invalid_shipping_rate', 'Pilih cara kirim dari penjual ini.');
            if (! $rate->is_pickup && blank($data['address'] ?? null)) {
                throw new DomainError('address_required', 'Alamat pengiriman wajib diisi.');
            }

            $subtotal = array_sum(array_column($lines, 'line_total'));
            $holdUntil = now()->addHours(RuleSetting::int('orders.hold_hours'))->startOfSecond();
            $number = DB::scalar("select nextval('order_number_seq')");
            $order = Order::query()->create([
                'number' => sprintf('ORD-%s-%06d', now('Asia/Jakarta')->year, $number),
                'buyer_user_id' => $user->id, 'seller_organization_id' => $seller->id, 'status' => 'menunggu_bayar',
                'subtotal' => $subtotal, 'shipping_fee' => $rate->fee, 'shipping_name' => $rate->name,
                'is_pickup' => $rate->is_pickup, 'total' => $subtotal + $rate->fee,
                'recipient_name' => $data['recipient_name'], 'recipient_phone' => $data['recipient_phone'],
                'address' => $rate->is_pickup ? null : $data['address'],
                'hold_expires_at' => $holdUntil, 'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
            ]);
            foreach ($lines as $line) {
                OrderItem::query()->create($line + ['order_id' => $order->id]);
            }
            foreach ($variants as $variant) {
                if ($products[$variant->product_id]->mode === 'stok') {
                    $variant->increment('reserved', $quantities[$variant->id]);
                }
            }

            $invoice = $this->invoices->handle($seller, $user, InvoicePurpose::Order, 'orders', $order->id, "order-{$order->id}",
                amount: $order->total, actor: $user, dueAt: $holdUntil, expires: true);
            $order->update(['invoice_id' => $invoice->id]);
            AuditLog::record($user, 'order.placed', $order, $seller->id);
            $order->wasRecentlyCreated = true;

            return $order;
        });
    }

    private function assertPreorder(Product $product, int $quantity): void
    {
        if ($product->mode !== 'preorder') {
            return;
        }
        if ($product->preorder_closes_at->isPast()) {
            throw new DomainError('preorder_closed', 'Masa pre-order sudah ditutup.', 409);
        }
        if ($product->preorder_quota !== null) {
            $taken = (int) OrderItem::query()->where('product_id', $product->id)
                ->whereIn('order_id', Order::query()->where('status', '!=', 'batal')->select('id'))->sum('quantity');
            if ($taken + $quantity > $product->preorder_quota) {
                throw new DomainError('preorder_full', 'Kuota pre-order sudah penuh.', 409);
            }
        }
    }

    private function unavailable(): DomainError
    {
        return new DomainError('product_not_available', 'Produk tidak tersedia.', 409);
    }
}
