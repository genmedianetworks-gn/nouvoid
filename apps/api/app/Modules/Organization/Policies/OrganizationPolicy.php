<?php

namespace App\Modules\Organization\Policies;

use App\Models\User;
use App\Modules\Organization\Models\Organization;

class OrganizationPolicy
{
    public function view(?User $user, Organization $organization): bool
    {
        return $organization->isPubliclyVisible();
    }

    /** Pengurus baru bisa dikenali lewat board_assignments (Stage 1B). Sampai itu, selalu ditolak. */
    public function viewStatusReason(User $user, Organization $organization): bool
    {
        return false;
    }
}
