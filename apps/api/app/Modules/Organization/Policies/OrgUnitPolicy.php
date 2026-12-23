<?php

namespace App\Modules\Organization\Policies;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;

class OrgUnitPolicy
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public function create(User $user, Organization $organization): bool
    {
        return $this->permissions->allows($user, Permission::ManageUnits, $organization);
    }

    public function manageSupervisory(User $user, Organization $organization): bool
    {
        return $organization->type === OrganizationType::National && SystemAdmin::isActive($user);
    }

    public function update(User $user, OrgUnit $unit): bool
    {
        return $unit->function === 'pengawas'
            ? $this->manageSupervisory($user, $unit->organization)
            : $this->create($user, $unit->organization);
    }
}
