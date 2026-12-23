<?php

namespace App\Modules\Governance\Elections\Models;

use App\Modules\Membership\Models\MemberProfile;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['election_id', 'member_profile_id', 'role', 'appointed_by', 'sk_document_id'])]
class CommitteeMember extends Model
{
    protected $table = 'election_committees';

    public function member(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class, 'member_profile_id');
    }
}
