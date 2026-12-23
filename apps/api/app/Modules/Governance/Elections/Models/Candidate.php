<?php

namespace App\Modules\Governance\Elections\Models;

use App\Modules\Governance\Models\Position;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['election_id', 'position_id', 'member_profile_id', 'chapter_id', 'vision', 'mission', 'status', 'screening_status', 'screening_note', 'nominated_by', 'screened_by', 'screened_at', 'consented_at', 'declined_at'])]
class Candidate extends Model
{
    protected function casts(): array
    {
        return ['consented_at' => 'datetime', 'declined_at' => 'datetime', 'screened_at' => 'datetime'];
    }

    public function election(): BelongsTo
    {
        return $this->belongsTo(Election::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class, 'member_profile_id');
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'chapter_id');
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }
}
