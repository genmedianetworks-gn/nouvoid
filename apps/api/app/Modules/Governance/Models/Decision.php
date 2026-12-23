<?php

namespace App\Modules\Governance\Models;

use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'type', 'organization_id', 'decider_level', 'subject_type', 'subject_id', 'subject_label', 'affected_user_id',
    'basis', 'evidence_disk', 'evidence_path', 'context', 'decided_by', 'decided_at', 'effective_from', 'effective_until',
])]
class Decision extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'context' => 'array', 'decided_at' => 'datetime',
            'effective_from' => 'date:Y-m-d', 'effective_until' => 'date:Y-m-d',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function appeal(): HasOne
    {
        return $this->hasOne(Appeal::class);
    }
}
