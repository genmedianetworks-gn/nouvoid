<?php

namespace App\Modules\Membership\Policies;

use App\Models\User;
use App\Modules\Membership\Models\Motorcycle;

class MotorcyclePolicy
{
    public function update(User $user, Motorcycle $motorcycle): bool
    {
        return $motorcycle->memberProfile->user_id === $user->id;
    }

    public function delete(User $user, Motorcycle $motorcycle): bool
    {
        return $this->update($user, $motorcycle);
    }
}
