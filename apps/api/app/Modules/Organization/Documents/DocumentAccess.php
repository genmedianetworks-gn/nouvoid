<?php

namespace App\Modules\Organization\Documents;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Builder;

/**
 * publik: siapa saja. anggota: anggota aktif organisasi itu atau di bawahnya. pengurus: pengurus harian
 * organisasi itu dan ketua di atasnya. Draf hanya untuk pengelola dokumen.
 */
class DocumentAccess
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public function canManage(User $user, Organization $organization): bool
    {
        return $this->permissions->allows($user, Permission::ManageDocuments, $organization);
    }

    public function canView(?User $user, OrgDocument $document): bool
    {
        return $this->restrict(OrgDocument::query()->whereKey($document->id), $user)->exists();
    }

    public function restrict(Builder $query, ?User $user): Builder
    {
        $public = fn (Builder $q) => $q->where('status', '!=', 'draf')->where('visibility', 'publik')
            ->whereIn('organization_id', Organization::query()->publiclyVisible()->select('id'));

        if ($user === null) {
            return $query->where($public);
        }

        $managed = $this->permissions->ownOrganizationIds($user, Permission::ManageDocuments);
        $officer = $this->officerOrganizationIds($user);
        $member = array_values(array_unique([...$this->memberOrganizationIds($user), ...$officer]));

        return $query->where(fn (Builder $q) => $q->where($public)
            ->orWhereIn('organization_id', $managed)
            ->orWhere(fn (Builder $q) => $q->where('status', '!=', 'draf')->where(fn (Builder $q) => $q
                ->where(fn (Builder $m) => $m->where('visibility', 'anggota')->whereIn('organization_id', $member))
                ->orWhere(fn (Builder $o) => $o->where('visibility', 'pengurus')->whereIn('organization_id', $officer)))));
    }

    /** Organisasi tempat user anggota, beserta induk-induknya. @return list<int> */
    private function memberOrganizationIds(User $user): array
    {
        $member = $user->memberProfile()->first();
        if ($member?->status !== MemberStatus::Active) {
            return [];
        }

        $ids = [];
        for ($organization = $member->activeMembership()->first()?->organization; $organization; $organization = $organization->parent) {
            $ids[] = $organization->id;
        }

        return $ids;
    }

    /** Organisasi tempat user pengurus, ditambah yang di bawahnya bila ia ketua. @return list<int> */
    private function officerOrganizationIds(User $user): array
    {
        return $this->permissions->officerGrants($user)->flatMap(function (array $grant) {
            $own = $grant['assignment']->organization;
            if (! $this->permissions->isRunning($own)) {
                return [];
            }
            if (! $grant['assignment']->is_head) {
                return [$own->id];
            }

            return match ($own->type) {
                OrganizationType::National => Organization::query()->pluck('id')->all(),
                OrganizationType::Regional => [$own->id, ...$own->children()->pluck('id')->all()],
                OrganizationType::Chapter => [$own->id],
            };
        })->unique()->values()->all();
    }
}
