<?php

namespace App\Modules\Membership\Policies;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;

class MemberProfilePolicy
{
    public function view(User $user, MemberProfile $profile): bool
    {
        return $profile->user_id === $user->id;
    }

    public function update(User $user, MemberProfile $profile): bool
    {
        return $profile->user_id === $user->id;
    }

    public function viewDirectory(User $user, Organization $organization): bool
    {
        return app(EffectivePermissions::class)->allows($user, Permission::ViewMembers, $organization);
    }
}
