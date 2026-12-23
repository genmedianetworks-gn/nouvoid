<?php

namespace App\Modules\Governance\Models;

use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'organization_id', 'regional_id', 'applicant_user_id', 'member_profile_id', 'mandate_basis', 'evidence_disk',
    'evidence_path', 'term_name', 'term_starts_on', 'term_ends_on', 'status', 'screened_by', 'screened_at',
    'moderated_by', 'moderated_at', 'rejection_reason', 'assignment_id',
])]
class ChapterHeadClaim extends Model
{
    public const OPEN = ['screening', 'moderasi'];

    protected function casts(): array
    {
        return [
            'term_starts_on' => 'date:Y-m-d', 'term_ends_on' => 'date:Y-m-d',
            'screened_at' => 'datetime', 'moderated_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function regional(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'regional_id');
    }

    public function memberProfile(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class);
    }
}
