<?php

namespace App\Modules\Partners\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RatingDowngrade extends Model
{
    public const OPEN = ['diusulkan', 'banding', 'berlaku'];

    protected $table = 'partner_rating_downgrades';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['figures' => 'array', 'from_rank' => 'integer', 'appeal_deadline_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }
}
