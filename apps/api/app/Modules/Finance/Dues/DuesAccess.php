<?php

namespace App\Modules\Finance\Dues;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Siapa boleh melihat iuran organisasi beserta nominalnya: pengurus pusat, pengurus regional
 * penerima, dan ketua chapter bersangkutan. Tidak termasuk bendahara chapter dan anggota.
 */
class DuesAccess
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public function canManage(User $user): bool
    {
        return $this->permissions->allows($user, Permission::ManageDues, Organization::national());
    }

    public function scopeChapterDues(Builder $query, User $user): void
    {
        $officerships = $this->officerships($user);
        if ($this->isNational($officerships)) {
            return;
        }
        $regionals = $officerships->filter(fn (array $g) => $g['assignment']->organization->type === OrganizationType::Regional)
            ->pluck('assignment.organization_id')->all();
        $heads = $officerships->filter(fn (array $g) => $g['assignment']->organization->type === OrganizationType::Chapter && $g['assignment']->is_head)
            ->pluck('assignment.organization_id')->all();

        $query->where(fn (Builder $q) => $q->whereIn('organization_id', $heads)
            ->orWhereHas('organization', fn (Builder $o) => $o->whereIn('parent_id', $regionals)));
    }

    public function scopeRegionalDues(Builder $query, User $user): void
    {
        $officerships = $this->officerships($user);
        if (! $this->isNational($officerships)) {
            $query->whereIn('organization_id', $officerships
                ->filter(fn (array $g) => $g['assignment']->organization->type === OrganizationType::Regional)
                ->pluck('assignment.organization_id')->all());
        }
    }

    private function isNational(Collection $officerships): bool
    {
        return $officerships->contains(fn (array $g) => $g['assignment']->organization->type === OrganizationType::National);
    }

    private function officerships(User $user): Collection
    {
        return $this->permissions->officerGrants($user)
            ->filter(fn (array $grant) => $this->permissions->isRunning($grant['assignment']->organization));
    }
}
