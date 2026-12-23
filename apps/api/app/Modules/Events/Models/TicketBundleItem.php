<?php

namespace App\Modules\Events\Models;

use App\Modules\Commerce\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu barang dalam paket tiket. Pembeli memilih varian (ukuran, lengan) dari produk ini. */
class TicketBundleItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_price' => 'integer'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
