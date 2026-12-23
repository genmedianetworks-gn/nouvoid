<?php

namespace App\Modules\Commerce\Actions;

use App\Models\User;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Content\MediaStorage;
use App\Modules\Events\Models\RegistrationGoods;
use App\Modules\Events\Models\TicketBundleItem;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Produk dan varian. Selisih harga varian berukuran dihitung di sini, bukan diisi client. */
class CatalogService
{
    public const MAX_PHOTOS = 5;

    public function __construct(private readonly MediaStorage $media) {}

    public function create(User $user, Organization $organization, array $data): Product
    {
        return DB::transaction(function () use ($user, $organization, $data) {
            $product = new Product([
                'organization_id' => $organization->id, 'organization_type' => $organization->type->value,
                'created_by' => $user->id, 'visibility' => 'publik', 'status' => 'draf',
                'size_surcharges' => [], 'long_sleeve_surcharge' => 0,
            ]);

            return $this->save($user, $product, $data, 'product.created');
        });
    }

    public function update(User $user, Product $product, array $data): Product
    {
        return DB::transaction(function () use ($user, $product, $data) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            if (isset($data['mode']) && $data['mode'] !== $product->mode && $this->ordered($product)) {
                throw new DomainError('product_locked', 'Mode produk yang sudah dipesan tidak bisa diubah.', 409);
            }

            return $this->save($user, $product, $data, 'product.updated');
        });
    }

    /** Yang sudah pernah dipesan diarsipkan; riwayat pesanan tetap utuh. */
    public function remove(User $user, Product $product): void
    {
        DB::transaction(function () use ($user, $product) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            AuditLog::record($user, 'product.removed', $product, $product->organization_id);
            if ($this->ordered($product)) {
                $product->update(['status' => 'diarsipkan']);

                return;
            }
            $this->media->attach($user, $product, [], self::MAX_PHOTOS);
            $product->variants()->delete();
            $product->delete();
        });
    }

    public function addVariant(User $user, Product $product, array $data): ProductVariant
    {
        return DB::transaction(function () use ($user, $product, $data) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            $variant = new ProductVariant(['product_id' => $product->id, 'stock' => 0, 'price_delta' => 0]);

            return $this->saveVariant($user, $product, $variant, $data, 'variant.created');
        });
    }

    public function updateVariant(User $user, ProductVariant $variant, array $data): ProductVariant
    {
        return DB::transaction(function () use ($user, $variant, $data) {
            $product = Product::query()->lockForUpdate()->findOrFail($variant->product_id);
            $variant = ProductVariant::query()->lockForUpdate()->findOrFail($variant->id);

            return $this->saveVariant($user, $product, $variant, $data, 'variant.updated');
        });
    }

    /** Varian yang sudah dipesan hanya dinonaktifkan. */
    public function removeVariant(User $user, ProductVariant $variant): void
    {
        DB::transaction(function () use ($user, $variant) {
            $variant = ProductVariant::query()->lockForUpdate()->findOrFail($variant->id);
            AuditLog::record($user, 'variant.removed', $variant, $variant->product->organization_id);
            OrderItem::query()->where('product_variant_id', $variant->id)->exists()
                || RegistrationGoods::query()->where('product_variant_id', $variant->id)->exists()
                ? $variant->update(['is_active' => false])
                : $variant->delete();
        });
    }

    private function ordered(Product $product): bool
    {
        return OrderItem::query()->where('product_id', $product->id)->exists()
            || RegistrationGoods::query()->where('product_id', $product->id)->exists()
            || TicketBundleItem::query()->where('product_id', $product->id)->exists();
    }

    private function save(User $user, Product $product, array $data, string $action): Product
    {
        $photos = $data['media_ids'] ?? null;
        unset($data['media_ids']);
        $product->fill($data);

        if ($product->mode === 'preorder' && $product->preorder_closes_at === null) {
            throw new DomainError('preorder_date_required', 'Pre-order wajib punya tanggal tutup.');
        }
        if ($product->mode === 'stok') {
            $product->preorder_closes_at = null;
            $product->preorder_quota = null;
        }
        if ($product->visibility === 'chapter' && $product->organization_type !== 'chapter') {
            throw new DomainError('invalid_visibility', 'Hanya produk chapter yang bisa dibatasi untuk chapter.');
        }
        if (array_diff(array_keys($product->size_surcharges ?? []), ['2XL', '3XL', '4XL', '5XL']) !== []) {
            throw new DomainError('invalid_price', 'Tambahan harga hanya untuk ukuran di atas XL.');
        }
        $product->save();

        foreach ($product->variants as $variant) {
            if ($variant->size !== null) {
                $variant->price_delta = $product->delta($variant->size, $variant->sleeve);
            }
            $this->assertPrice($product, $variant);
            $variant->save();
        }
        if ($photos !== null) {
            $this->media->attach($user, $product, $photos, self::MAX_PHOTOS);
        }
        AuditLog::record($user, $action, $product, $product->organization_id);

        return $product->refresh();
    }

    private function saveVariant(User $user, Product $product, ProductVariant $variant, array $data, string $action): ProductVariant
    {
        $variant->fill($data);
        if ($variant->size !== null) {
            $variant->price_delta = $product->delta($variant->size, $variant->sleeve);
        }
        if ($product->mode === 'preorder') {
            $variant->stock = 0;
        }
        if ($variant->stock < (int) $variant->reserved) {
            throw new DomainError('stock_below_reserved', 'Stok tidak boleh kurang dari yang sedang ditahan pesanan.', 409);
        }
        $this->assertPrice($product, $variant);
        try {
            DB::transaction(fn () => $variant->save());
        } catch (UniqueConstraintViolationException) {
            throw new DomainError('sku_taken', 'SKU ini sudah dipakai.', 409);
        }
        AuditLog::record($user, $action, $variant, $product->organization_id);

        return $variant->refresh();
    }

    private function assertPrice(Product $product, ProductVariant $variant): void
    {
        if ($product->base_price + $variant->price_delta < 1) {
            throw new DomainError('invalid_price', 'Harga akhir varian harus lebih dari nol.');
        }
    }
}
