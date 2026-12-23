<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\Models\RegistrationGoods;
use App\Modules\Events\Models\TicketType;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/**
 * Paket tiket dengan barang: isi paket, tahanan stok, ganti ukuran, serah terima, dan rekap vendor.
 * Urutan kunci: invoice, tiket, event, jenis tiket, produk menurut id, varian menurut id.
 */
class Packages
{
    public const POLICY = 'Bila penyelenggara membatalkan event, hanya bagian tiket yang dikembalikan dan barang paket tetap menjadi hak Anda. '
        .'Bila Anda membatalkan sendiri, uang tidak dikembalikan dan barang tetap menjadi hak Anda.';

    /** @param  array{package_deadline_at: \DateTimeInterface, handover: string, shipping_fee: int}  $data */
    public function settings(User $user, Event $event, array $data): Event
    {
        return DB::transaction(function () use ($user, $event, $data) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $this->assertPaid($event);
            $current = $event->package_deadline_at;
            $next = $data['package_deadline_at'];
            if ($current === null || ! $current->equalTo($next)) {
                if ($current !== null && $current->isPast()) {
                    throw new DomainError('deadline_passed', 'Batas pesan paket sudah lewat dan tidak bisa diubah.', 409);
                }
                $sold = RegistrationGoods::query()->whereIn('registration_id', $event->registrations()->select('id'))->exists();
                if ($next <= now() || $next > $event->starts_at || ($sold && $current !== null && $next < $current)) {
                    throw new DomainError('invalid_deadline', 'Batas pesan paket harus di masa depan, paling lambat saat event dimulai, dan hanya bisa diperpanjang setelah ada pembeli.');
                }
            }
            $before = $event->attributesToArray();
            $event->update($data);
            AuditLog::record($user, 'package.settings', $event, $event->organization_id, $before);

            return $event;
        });
    }

    /** @param  list<array{product_id: int, color?: ?string, quantity: int, unit_price: int}>  $items */
    public function setItems(User $user, TicketType $type, array $items): TicketType
    {
        return DB::transaction(function () use ($user, $type, $items) {
            $event = Event::query()->lockForUpdate()->findOrFail($type->event_id);
            $type = TicketType::query()->lockForUpdate()->findOrFail($type->id);
            $this->assertPaid($event);
            if (EventRegistration::query()->where('ticket_type_id', $type->id)->exists()) {
                throw new DomainError('bundle_locked', 'Isi paket tidak bisa diubah setelah ada pembeli.', 409);
            }
            $seen = [];
            foreach ($items as $item) {
                $color = $item['color'] ?? null;
                $product = Product::query()->where('organization_id', $event->organization_id)->where('status', 'aktif')->find($item['product_id']);
                if ($product === null || ! $product->variants()->where('is_active', true)->when($color, fn ($q) => $q->where('color', $color))->exists()
                    || isset($seen[$key = "{$item['product_id']}|{$color}"])) {
                    throw new DomainError('product_not_available', 'Produk paket harus aktif, punya varian, milik penyelenggara, dan tidak ganda.', 409);
                }
                $seen[$key] = true;
            }
            if ($items !== [] && $type->status === 'dibuka' && $event->package_deadline_at === null) {
                throw new DomainError('deadline_required', 'Isi dulu batas pesan paket.', 409);
            }
            $type->bundleItems()->delete();
            foreach ($items as $item) {
                $type->bundleItems()->create([
                    'product_id' => $item['product_id'], 'color' => $item['color'] ?? null,
                    'quantity' => $item['quantity'], 'unit_price' => $item['unit_price'],
                ]);
            }
            AuditLog::record($user, 'package.items', $type, $event->organization_id);

            return $type->load('bundleItems');
        });
    }

    public function isOpen(Event $event): bool
    {
        return $event->package_deadline_at !== null && $event->package_deadline_at->isFuture();
    }

    /**
     * Memeriksa pilihan pembeli dan mengunci produk serta varian. Panggil di dalam transaksi pembelian.
     *
     * @param  array{goods?: list<array{bundle_item_id: int, variant_id: int}>, handover_method?: ?string,
     *     recipient_name?: ?string, recipient_phone?: ?string, address?: ?string}  $choice
     * @return array{lines: list<array<string, mixed>>, goods_amount: int, shipping_fee: int, attributes: array<string, mixed>}
     */
    public function plan(Event $event, TicketType $type, array $choice): array
    {
        $items = $type->bundleItems()->get();
        $chosen = [];
        foreach ($choice['goods'] ?? [] as $row) {
            $chosen[(int) $row['bundle_item_id']] = (int) $row['variant_id'];
        }
        if (array_diff(array_keys($chosen), $items->pluck('id')->all()) !== []) {
            throw new DomainError('invalid_variant', 'Pilihan barang tidak sesuai isi paket.');
        }
        if ($items->isEmpty()) {
            return ['lines' => [], 'goods_amount' => 0, 'shipping_fee' => 0, 'attributes' => []];
        }
        if (! $this->isOpen($event)) {
            throw new DomainError('package_closed', 'Batas pesan paket sudah lewat.', 409);
        }
        if (count($chosen) !== $items->count()) {
            throw new DomainError('variant_required', 'Pilih ukuran untuk setiap barang paket.');
        }

        $products = Product::query()->whereIn('id', $items->pluck('product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $variants = ProductVariant::query()->whereIn('id', $chosen)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $lines = [];
        $need = [];
        foreach ($items as $item) {
            $product = $products[$item->product_id];
            $variant = $variants->get($chosen[$item->id]);
            if ($product->status !== 'aktif') {
                throw new DomainError('product_not_available', 'Barang paket ini sedang tidak tersedia.', 409);
            }
            if ($variant === null || ! $variant->is_active || $variant->product_id !== $item->product_id
                || ($item->color !== null && $variant->color !== $item->color) || $item->unit_price + $variant->price_delta < 1) {
                throw new DomainError('invalid_variant', 'Pilihan barang tidak sesuai isi paket.');
            }
            $unit = $item->unit_price + $variant->price_delta;
            $need[$variant->id] = ($need[$variant->id] ?? 0) + $item->quantity;
            $lines[] = [
                'bundle_item_id' => $item->id, 'product_id' => $product->id, 'product_variant_id' => $variant->id,
                'product_name' => $product->name, 'sku' => $variant->sku, 'size' => $variant->size, 'sleeve' => $variant->sleeve,
                'color' => $variant->color, 'unit_price' => $unit, 'quantity' => $item->quantity, 'line_total' => $unit * $item->quantity,
            ];
        }
        foreach ($need as $id => $quantity) {
            $variant = $variants[$id];
            if ($products[$variant->product_id]->mode === 'stok' && $variant->stock - $variant->reserved < $quantity) {
                throw new DomainError('out_of_stock', "Stok {$variant->sku} tidak cukup.", 409);
            }
        }
        foreach ($products as $product) {
            $this->assertPreorder($product, (int) array_sum(array_column(
                array_filter($lines, fn (array $line) => $line['product_id'] === $product->id), 'quantity')));
        }

        $method = $event->handover === 'keduanya' ? ($choice['handover_method'] ?? null) : $event->handover;
        if (! in_array($method, ['ambil', 'kirim'], true)) {
            throw new DomainError('handover_required', 'Pilih ambil di lokasi atau dikirim.');
        }
        $attributes = ['handover_method' => $method, 'goods_status' => 'menunggu', 'goods_stock' => 'ditahan'];
        if ($method === 'kirim') {
            foreach (['recipient_name', 'recipient_phone', 'address'] as $field) {
                if (blank($choice[$field] ?? null)) {
                    throw new DomainError('address_required', 'Isi nama penerima, nomor HP, dan alamat pengiriman.');
                }
                $attributes[$field] = trim($choice[$field]);
            }
        }

        return [
            'lines' => $lines, 'goods_amount' => (int) array_sum(array_column($lines, 'line_total')),
            'shipping_fee' => $method === 'kirim' ? $event->shipping_fee : 0, 'attributes' => $attributes,
        ];
    }

    /** @param  list<array<string, mixed>>  $lines */
    public function hold(EventRegistration $registration, array $lines): void
    {
        if ($lines === []) {
            return;
        }
        foreach ($lines as $line) {
            RegistrationGoods::query()->create($line + ['registration_id' => $registration->id]);
        }
        $this->adjust($registration, stock: 0, reserved: 1);
    }

    /** Uang barang masuk: tahanan menjadi penjualan. */
    public function sell(EventRegistration $registration): void
    {
        if ($registration->goods_stock === 'ditahan') {
            $this->adjust($registration, stock: -1, reserved: -1);
            $registration->update(['goods_stock' => 'terjual']);
        }
    }

    /** Tidak jadi dibayar: tahanan dilepas. Barang yang sudah dibayar tidak disentuh. */
    public function release(EventRegistration $registration): void
    {
        if ($registration->goods_stock === 'ditahan') {
            $this->adjust($registration, stock: 0, reserved: -1);
            $registration->update(['goods_stock' => 'dilepas']);
        }
    }

    /** @param  list<array{bundle_item_id: int, variant_id: int}>  $goods */
    public function changeSize(User $user, EventRegistration $registration, array $goods): EventRegistration
    {
        return DB::transaction(function () use ($user, $registration, $goods) {
            Invoice::query()->lockForUpdate()->findOrFail($registration->invoice_id);
            $registration = EventRegistration::query()->lockForUpdate()->findOrFail($registration->id);
            $event = $registration->event;
            if (! $this->isOpen($event) || $registration->goods_status !== 'menunggu') {
                throw new DomainError('size_locked', 'Ukuran sudah terkunci.', 409);
            }
            if (! in_array($registration->goods_stock, ['ditahan', 'terjual'], true)) {
                throw new DomainError('size_locked', 'Tiket ini tidak lagi punya barang paket.', 409);
            }
            $lines = $registration->goods()->get()->keyBy('bundle_item_id');
            $productIds = $lines->pluck('product_id');
            $products = Product::query()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $ids = $lines->pluck('product_variant_id')->concat(array_column($goods, 'variant_id'))->unique();
            $variants = ProductVariant::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $before = $lines->map(fn (RegistrationGoods $line) => $line->sku)->values()->all();
            foreach ($goods as $row) {
                $line = $lines->get((int) $row['bundle_item_id']);
                $next = $variants->get((int) $row['variant_id']);
                $old = $line === null ? null : $variants[$line->product_variant_id];
                if ($line === null || $next === null || $next->product_id !== $line->product_id || $next->color !== $line->color) {
                    throw new DomainError('invalid_variant', 'Pilihan barang tidak sesuai isi paket.');
                }
                if ($next->id === $old->id) {
                    continue;
                }
                if (! $next->is_active) {
                    throw new DomainError('invalid_variant', 'Varian ini tidak tersedia.');
                }
                // Invoice sudah terbit; hanya varian dengan harga sama yang bisa ditukar.
                if ($next->price_delta !== $old->price_delta) {
                    throw new DomainError('price_differs', 'Ukuran ini berbeda harga sehingga tidak bisa ditukar.', 409);
                }
                if ($products[$line->product_id]->mode === 'stok') {
                    if ($next->stock - $next->reserved < $line->quantity) {
                        throw new DomainError('out_of_stock', "Stok {$next->sku} tidak cukup.", 409);
                    }
                    $column = $registration->goods_stock === 'ditahan' ? 'reserved' : 'stock';
                    $sign = $column === 'reserved' ? 1 : -1;
                    $old->update([$column => $old->{$column} - $sign * $line->quantity]);
                    $next->update([$column => $next->{$column} + $sign * $line->quantity]);
                }
                $line->update(['product_variant_id' => $next->id, 'sku' => $next->sku, 'size' => $next->size, 'sleeve' => $next->sleeve]);
            }
            AuditLog::record($user, 'ticket.goods_changed', $registration, $event->organization_id,
                ['sku' => $before]);

            return $registration;
        });
    }

    /** @param  array{status: string, courier?: ?string, tracking_number?: ?string}  $data */
    public function handOver(User $actor, EventRegistration $registration, array $data): EventRegistration
    {
        return DB::transaction(function () use ($actor, $registration, $data) {
            $registration = EventRegistration::query()->lockForUpdate()->findOrFail($registration->id);
            if ($registration->goods_status === null) {
                throw new DomainError('no_goods', 'Tiket ini tidak berisi barang.', 409);
            }
            if ($registration->goods_stock !== 'terjual') {
                throw new DomainError('ticket_not_paid', 'Barang baru bisa diserahkan setelah lunas.', 409);
            }
            $expected = $registration->handover_method === 'kirim' ? 'dikirim' : 'diambil';
            if ($registration->goods_status !== 'menunggu' || $data['status'] !== $expected) {
                throw new DomainError('invalid_transition', 'Status barang tidak bisa diubah seperti itu.', 409);
            }
            if ($expected === 'dikirim' && (blank($data['courier'] ?? null) || blank($data['tracking_number'] ?? null))) {
                throw new DomainError('tracking_required', 'Isi kurir dan nomor resi.');
            }
            $before = $registration->attributesToArray();
            $registration->update([
                'goods_status' => $expected, 'goods_handed_at' => now(), 'goods_handed_by' => $actor->id,
                'courier' => $expected === 'dikirim' ? $data['courier'] : null,
                'tracking_number' => $expected === 'dikirim' ? $data['tracking_number'] : null,
            ]);
            AuditLog::record($actor, 'ticket.goods_handed', $registration, $registration->event->organization_id, $before);

            return $registration;
        });
    }

    /** Jumlah per varian yang dikirim ke vendor. Final setelah batas lewat dan tidak ada yang menunggu bayar. */
    public function recap(Event $event): array
    {
        $rows = RegistrationGoods::query()
            ->join('event_registrations as r', 'r.id', '=', 'registration_goods.registration_id')
            ->where('r.event_id', $event->id)->whereIn('r.goods_stock', ['ditahan', 'terjual'])
            ->groupBy('product_variant_id', 'product_name', 'sku', 'size', 'sleeve', 'color')
            ->orderBy('product_name')->orderBy('product_variant_id')
            ->selectRaw("product_variant_id as variant_id, product_name, sku, size, sleeve, color,
                coalesce(sum(quantity) filter (where r.goods_stock = 'terjual'), 0)::int as paid,
                coalesce(sum(quantity) filter (where r.goods_stock = 'ditahan'), 0)::int as waiting")
            ->toBase()->get();

        return [
            'data' => $rows,
            'deadline_at' => $event->package_deadline_at,
            'final' => $event->package_deadline_at !== null && $event->package_deadline_at->isPast() && $rows->sum('waiting') === 0,
        ];
    }

    private function assertPaid(Event $event): void
    {
        if ($event->mode !== 'berbayar') {
            throw new DomainError('not_paid_event', 'Paket hanya untuk event berbayar.', 409);
        }
    }

    private function adjust(EventRegistration $registration, int $stock, int $reserved): void
    {
        $quantities = $registration->goods()->get()->groupBy('product_variant_id')->map->sum('quantity');
        $variants = ProductVariant::query()->whereIn('id', $quantities->keys())->orderBy('id')->lockForUpdate()->with('product')->get();
        foreach ($variants as $variant) {
            if ($variant->product->mode === 'stok') {
                $variant->update([
                    'stock' => $variant->stock + $stock * $quantities[$variant->id],
                    'reserved' => $variant->reserved + $reserved * $quantities[$variant->id],
                ]);
            }
        }
    }

    private function assertPreorder(Product $product, int $quantity): void
    {
        if ($product->mode !== 'preorder') {
            return;
        }
        if ($product->preorder_closes_at->isPast()) {
            throw new DomainError('preorder_closed', 'Masa pre-order sudah ditutup.', 409);
        }
        if ($product->preorder_quota !== null && self::preordered($product->id) + $quantity > $product->preorder_quota) {
            throw new DomainError('preorder_full', 'Kuota pre-order sudah penuh.', 409);
        }
    }

    /** Kuota pre-order dipakai bersama oleh pesanan toko dan paket tiket. */
    public static function preordered(int $productId): int
    {
        return (int) OrderItem::query()->where('product_id', $productId)
            ->whereIn('order_id', DB::table('orders')->where('status', '!=', 'batal')->select('id'))->sum('quantity')
            + (int) RegistrationGoods::query()->where('product_id', $productId)
                ->whereIn('registration_id', EventRegistration::query()->where('goods_stock', '!=', 'dilepas')->select('id'))->sum('quantity');
    }
}
