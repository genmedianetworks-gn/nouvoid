<?php

namespace App\Modules\Governance\Elections\Models;

use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['election_id', 'chapter_id', 'regional_id', 'head_member_profile_id', 'head_user_id'])]
class ElectionVoter extends Model
{
    public $timestamps = false;

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'chapter_id');
    }

    public function head(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class, 'head_member_profile_id');
    }
}
