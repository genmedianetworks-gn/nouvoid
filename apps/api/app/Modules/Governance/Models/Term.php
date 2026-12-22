<?php

namespace App\Modules\Governance\Models;

use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['organization_id', 'name', 'starts_on', 'ends_on', 'status'])]
class Term extends Model
{
    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function isExpired(string $today): bool
    {
        return $this->ends_on->toDateString() < $today;
    }
}
