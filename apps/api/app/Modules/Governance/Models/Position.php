<?php

namespace App\Modules\Governance\Models;

use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['organization_id', 'organization_type', 'org_unit_id', 'name', 'level', 'sort_order', 'role_id', 'is_head', 'status'])]
class Position extends Model
{
    protected function casts(): array
    {
        return ['is_head' => 'boolean'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(OrgUnit::class, 'org_unit_id');
    }

    public function isSupervisory(): bool
    {
        return $this->unit?->function === 'pengawas';
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
