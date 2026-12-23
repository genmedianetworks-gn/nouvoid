<?php

namespace App\Modules\Governance\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['decision_id', 'appellant_user_id', 'reason', 'status', 'reviewer_user_id', 'review_note', 'restoration', 'decided_at'])]
class Appeal extends Model
{
    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function decision(): BelongsTo
    {
        return $this->belongsTo(Decision::class);
    }
}
