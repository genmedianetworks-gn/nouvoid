<?php

namespace App\Modules\Governance\Policies;

use App\Models\User;
use App\Modules\Governance\AppealAccess;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\Decision;
use App\Modules\Organization\Models\Organization;

class DecisionPolicy
{
    public function __construct(private readonly EffectivePermissions $permissions, private readonly AppealAccess $access) {}

    public function view(User $user, Decision $decision): bool
    {
        return $this->access->canView($user, $decision);
    }

    public function record(User $user, Organization $organization): bool
    {
        return $this->permissions->allows($user, Permission::RecordDecisions, $organization);
    }
}
