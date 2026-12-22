<?php

namespace App\Modules\Governance\Policies;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;

class TermPolicy
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    /** Daftar periode dan riwayat pengurus. */
    public function viewAny(User $user, Organization $organization): bool
    {
        return $this->permissions->allows($user, Permission::ManageTerms, $organization)
            || $this->permissions->allows($user, Permission::ManageAssignments, $organization)
            || $this->isAdminOfNational($user, $organization);
    }

    public function create(User $user, Organization $organization): bool
    {
        return $this->permissions->allows($user, Permission::ManageTerms, $organization)
            || $this->isAdminOfNational($user, $organization);
    }

    /** Draf boleh diubah sendiri; setelah berjalan hanya oleh organisasi di atasnya. */
    public function update(User $user, Term $term): bool
    {
        return $term->status === 'draf'
            ? $this->create($user, $term->organization)
            : $this->permissions->allowsFromAbove($user, Permission::ManageTerms, $term->organization);
    }

    /** Mengaktifkan dan menutup. */
    public function transition(User $user, Term $term): bool
    {
        return $this->permissions->allowsFromAbove($user, Permission::ManageTerms, $term->organization)
            || $this->isAdminOfNational($user, $term->organization);
    }

    private function isAdminOfNational(User $user, Organization $organization): bool
    {
        return $organization->type === OrganizationType::National && SystemAdmin::isActive($user);
    }
}
