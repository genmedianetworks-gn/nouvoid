<?php

namespace App\Modules\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderRefund extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'refunded_on' => 'date:Y-m-d'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
