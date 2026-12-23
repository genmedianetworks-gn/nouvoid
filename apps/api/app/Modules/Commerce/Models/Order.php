<?php

namespace App\Modules\Commerce\Models;

use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Data penerima disembunyikan agar tidak ikut tersalin ke audit log. */
#[Hidden(['recipient_name', 'recipient_phone', 'address'])]
class Order extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'subtotal' => 'integer', 'shipping_fee' => 'integer', 'total' => 'integer', 'tax_amount' => 'integer',
            'is_pickup' => 'boolean', 'hold_expires_at' => 'datetime', 'paid_at' => 'datetime', 'completed_at' => 'datetime',
        ];
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_user_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'seller_organization_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class)->orderBy('id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(OrderRefund::class)->orderBy('id');
    }
}
