<?php

namespace App\Modules\Events\Models;

use App\Modules\Membership\Models\MemberProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventCommittee extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['removed_at' => 'datetime'];
    }

    public function memberProfile(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class);
    }
}
