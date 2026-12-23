<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TicketType extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['price' => 'integer', 'quota' => 'integer', 'seats_taken' => 'integer', 'payment_hours' => 'integer', 'sales_start_at' => 'datetime', 'sales_end_at' => 'datetime'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function bundleItems(): HasMany
    {
        return $this->hasMany(TicketBundleItem::class)->orderBy('id');
    }
}
