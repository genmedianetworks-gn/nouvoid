<?php

namespace App\Modules\Commerce\Models;

use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    /** Nama pemilik di tabel media. */
    public const KIND = 'product';

    public const SIZES = ['XS', 'S', 'M', 'L', 'XL', '2XL', '3XL', '4XL', '5XL'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'base_price' => 'integer', 'long_sleeve_surcharge' => 'integer', 'preorder_quota' => 'integer',
            'preorder_closes_at' => 'datetime', 'size_surcharges' => 'array',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('id');
    }

    /** Harga dasar berlaku sampai XL; ukuran di atasnya dan lengan panjang menambah. */
    public function delta(?string $size, ?string $sleeve): int
    {
        return (int) ($this->size_surcharges[$size] ?? 0) + ($sleeve === 'panjang' ? $this->long_sleeve_surcharge : 0);
    }
}
