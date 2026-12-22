<?php

namespace App\Modules\Membership\Models;

use App\Models\User;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Membership\Enums\MemberType;
use Database\Factories\MemberProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Nomor, jenis, dan status sengaja tidak fillable: hanya server yang menentukannya. */
#[Fillable(['full_name', 'city'])]
class MemberProfile extends Model
{
    /** @use HasFactory<MemberProfileFactory> */
    use HasFactory;

    protected static function newFactory(): MemberProfileFactory
    {
        return MemberProfileFactory::new();
    }

    protected function casts(): array
    {
        return ['type' => MemberType::class, 'status' => MemberStatus::class, 'joined_at' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function motorcycles(): HasMany
    {
        return $this->hasMany(Motorcycle::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(OrgMember::class);
    }

    public function activeMembership(): HasOne
    {
        return $this->hasOne(OrgMember::class)->whereNull('left_at');
    }
}
