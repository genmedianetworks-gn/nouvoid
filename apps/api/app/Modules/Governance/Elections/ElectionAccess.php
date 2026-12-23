<?php

namespace App\Modules\Governance\Elections;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Elections\Models\Candidate;
use App\Modules\Governance\Elections\Models\CommitteeMember;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\ElectionVoter;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Builder;

/**
 * Siapa melihat dan mengurus pemilihan. Munas terlihat semua anggota aktif, musda anggota wilayahnya;
 * pengurus di atasnya, dewan pengawas, panitia, pemilih tercatat, dan calon juga melihat.
 */
class ElectionAccess
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    /** Membuat pemilihan dan menunjuk panitia: dewan pengawas untuk munas, ketua pusat untuk musda. */
    public function canOrganize(User $user, Organization $organization): bool
    {
        return $this->permissions->allows($user, Permission::ManageElections, $organization);
    }

    public function seat(User $user, Election $election): ?CommitteeMember
    {
        $member = $user->memberProfile()->first();

        return $member?->status !== MemberStatus::Active ? null : CommitteeMember::query()
            ->where('election_id', $election->rootId())->where('member_profile_id', $member->id)->first();
    }

    public function isCommittee(User $user, Election $election): bool
    {
        return $this->seat($user, $election) !== null;
    }

    public function isChair(User $user, Election $election): bool
    {
        return $this->seat($user, $election)?->role === 'ketua';
    }

    public function voter(User $user, Election $election): ?ElectionVoter
    {
        return ElectionVoter::query()->where('election_id', $election->id)->where('head_user_id', $user->id)->first();
    }

    public function isCandidate(User $user, Election $election): bool
    {
        return Candidate::query()->whereIn('election_id', $election->chain()->select('id'))
            ->whereHas('member', fn ($q) => $q->where('user_id', $user->id))->exists();
    }

    public function canView(User $user, Election $election): bool
    {
        return $this->restrict(Election::query()->whereKey($election->id), $user)->exists();
    }

    public function restrict(Builder $query, User $user): Builder
    {
        $grants = $this->permissions->grants($user);
        // Dewan pengawas dan pengurus pusat melihat semuanya.
        if ($grants->contains(fn (array $g) => $g['assignment']->organization->type === OrganizationType::National)) {
            return $query;
        }

        $member = $user->memberProfile()->first();
        $active = $member?->status === MemberStatus::Active;
        $home = $active ? $member->activeMembership()->first()?->organization : null;
        $regions = array_filter([
            $home?->type === OrganizationType::Chapter ? $home->parent_id : null,
            $home?->type === OrganizationType::Regional ? $home->id : null,
            ...$grants->map(fn (array $g) => $g['assignment']->organization)
                ->filter(fn (Organization $o) => $o->type === OrganizationType::Regional)->pluck('id')->all(),
        ]);
        $seats = $active ? CommitteeMember::query()->where('member_profile_id', $member->id)->pluck('election_id')->all() : [];

        return $query->where(fn (Builder $q) => $q
            ->whereIn('organization_id', $regions)
            ->when($active, fn (Builder $q) => $q->orWhere('forum', 'munas'))
            ->orWhereIn('id', $seats)->orWhereIn('root_election_id', $seats)
            ->orWhereHas('voters', fn (Builder $v) => $v->where('head_user_id', $user->id))
            ->orWhereHas('candidates', fn (Builder $c) => $c->whereHas('member', fn ($m) => $m->where('user_id', $user->id))));
    }
}
