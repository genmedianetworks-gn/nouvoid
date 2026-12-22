<?php

namespace App\Modules\Organization\Policies;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;

class OrgUnitPolicy
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public function create(User $user, Organization $organization): bool
    {
        return $this->permissions->allows($user, Permission::ManageUnits, $organization);
    }

    public function update(User $user, OrgUnit $unit): bool
    {
        return $this->create($user, $unit->organization);
    }
}
