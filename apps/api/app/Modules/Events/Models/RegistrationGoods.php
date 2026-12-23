<?php

namespace App\Modules\Events\Models;

use App\Modules\Commerce\Models\ProductVariant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Barang paket milik satu tiket: salinan nama dan harga saat dibeli. */
class RegistrationGoods extends Model
{
    protected $table = 'registration_goods';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['unit_price' => 'integer', 'quantity' => 'integer', 'line_total' => 'integer'];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
