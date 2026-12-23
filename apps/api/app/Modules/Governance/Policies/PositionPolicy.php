<?php

namespace App\Modules\Governance\Policies;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;

class PositionPolicy
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public function create(User $user, Organization $organization): bool
    {
        return $this->permissions->allows($user, Permission::ManagePositions, $organization);
    }

    public function manageSupervisory(User $user, Organization $organization): bool
    {
        return $organization->type === OrganizationType::National && SystemAdmin::isActive($user);
    }

    public function update(User $user, Position $position): bool
    {
        return $position->isSupervisory()
            ? $this->manageSupervisory($user, $position->organization)
            : $this->create($user, $position->organization);
    }
}
