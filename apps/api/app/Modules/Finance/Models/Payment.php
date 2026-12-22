<?php

namespace App\Modules\Finance\Models;

use App\Modules\Finance\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class, 'amount' => 'integer', 'excess_amount' => 'integer',
            'transferred_on' => 'date:Y-m-d', 'verified_at' => 'datetime',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function proof(): BelongsTo
    {
        return $this->belongsTo(PaymentProof::class, 'proof_id');
    }
}
