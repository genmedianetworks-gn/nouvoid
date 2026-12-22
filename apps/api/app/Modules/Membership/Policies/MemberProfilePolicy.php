<?php

namespace App\Modules\Membership\Policies;

use App\Models\User;
use App\Modules\Membership\Models\MemberProfile;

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
}
