<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Jejak satu undian. Hanya hasil (diterima atau tidak hadir) yang boleh diisi sesudahnya. */
class PrizeDraw extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['idempotency_key', 'request_fingerprint'];

    protected function casts(): array
    {
        return [
            'eligible_ids' => 'array', 'eligible_count' => 'integer', 'unit_no' => 'integer', 'attempt' => 'integer',
            'drawn_at' => 'datetime', 'outcome_at' => 'datetime',
        ];
    }

    public function prize(): BelongsTo
    {
        return $this->belongsTo(EventPrize::class, 'prize_id');
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'winner_registration_id');
    }
}
