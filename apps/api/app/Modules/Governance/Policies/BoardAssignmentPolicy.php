<?php

namespace App\Modules\Governance\Policies;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;

class BoardAssignmentPolicy
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    /** Pengurus selain ketua. */
    public function create(User $user, Organization $organization): bool
    {
        return $this->permissions->allows($user, Permission::ManageAssignments, $organization);
    }

    /** Ketua tidak pernah diputuskan oleh organisasinya sendiri. */
    public function appointHead(User $user, Organization $organization): bool
    {
        return match ($organization->type) {
            OrganizationType::National => SystemAdmin::isActive($user),
            OrganizationType::Regional => $this->permissions->allowsFromAbove($user, Permission::ManageAssignments, $organization),
            OrganizationType::Chapter => $this->permissions->allowsFromAbove($user, Permission::RecognizeChapterHead, $organization),
        };
    }

    /** Dewan pengawas diisi admin sistem, bukan oleh pengurus yang diawasinya (keputusan 6A-7). */
    public function manageSupervisory(User $user, Organization $organization): bool
    {
        return $organization->type === OrganizationType::National && SystemAdmin::isActive($user);
    }

    public function end(User $user, BoardAssignment $assignment): bool
    {
        if ($assignment->position->isSupervisory()) {
            return $this->manageSupervisory($user, $assignment->organization);
        }

        return $assignment->is_head
            ? $this->appointHead($user, $assignment->organization)
            : $this->create($user, $assignment->organization);
    }
}
