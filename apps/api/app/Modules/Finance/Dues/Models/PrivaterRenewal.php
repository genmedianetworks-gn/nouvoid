<?php

namespace App\Modules\Finance\Dues\Models;

use App\Modules\Finance\Models\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrivaterRenewal extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['periods' => 'integer', 'covers_from' => 'date:Y-m-d', 'covers_to' => 'date:Y-m-d'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
