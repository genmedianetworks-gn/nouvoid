<?php

namespace App\Modules\Governance\Policies;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\ChapterHeadClaim;
use Illuminate\Database\Eloquent\Builder;

class HeadClaimPolicy
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public function view(User $user, ChapterHeadClaim $claim): bool
    {
        return $this->restrict(ChapterHeadClaim::query()->whereKey($claim->id), $user)->exists();
    }

    /** Pengaju, regional pemeriksa, dan moderator pusat. */
    public function restrict(Builder $query, User $user): Builder
    {
        $regionals = $this->permissions->grants($user)
            ->filter(fn (array $g) => $g['permissions']->contains('permission', Permission::ScreenChapterHeads->value))
            ->map(fn (array $g) => $g['assignment']->organization_id)->unique()->values()->all();

        if ($this->permissions->holdsAnywhere($user, Permission::ModerateChapterHeads)) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q->where('applicant_user_id', $user->id)->orWhereIn('regional_id', $regionals));
    }

    public function screen(User $user, ChapterHeadClaim $claim): bool
    {
        return $this->permissions->allows($user, Permission::ScreenChapterHeads, $claim->organization);
    }

    public function moderate(User $user, ChapterHeadClaim $claim): bool
    {
        return $this->permissions->allows($user, Permission::ModerateChapterHeads, $claim->organization);
    }
}
