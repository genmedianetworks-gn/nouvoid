<?php

namespace App\Modules\Governance\Policies;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\Position;
use App\Modules\Organization\Models\Organization;

class PositionPolicy
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public function create(User $user, Organization $organization): bool
    {
        return $this->permissions->allows($user, Permission::ManagePositions, $organization);
    }

    public function update(User $user, Position $position): bool
    {
        return $this->create($user, $position->organization);
    }
}
