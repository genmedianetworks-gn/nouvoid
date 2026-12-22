<?php

namespace App\Modules\Organization\Policies;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Organization\Models\Organization;

class OrganizationPolicy
{
    public function view(?User $user, Organization $organization): bool
    {
        return $organization->isPubliclyVisible();
    }

    public function viewStatusReason(User $user, Organization $organization): bool
    {
        return app(EffectivePermissions::class)->allows($user, Permission::ViewStatusReason, $organization);
    }
}
