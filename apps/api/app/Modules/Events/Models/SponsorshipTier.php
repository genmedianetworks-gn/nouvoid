<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SponsorshipTier extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['benefits' => 'array', 'min_amount' => 'integer', 'quota' => 'integer', 'slots_taken' => 'integer'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
