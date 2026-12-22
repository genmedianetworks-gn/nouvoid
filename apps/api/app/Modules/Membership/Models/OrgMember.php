<?php

namespace App\Modules\Membership\Models;

use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['organization_id', 'organization_type', 'joined_at', 'left_at', 'status', 'paid_until'])]
class OrgMember extends Model
{
    protected function casts(): array
    {
        return ['joined_at' => 'date', 'left_at' => 'date', 'paid_until' => 'date'];
    }

    public function memberProfile(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
