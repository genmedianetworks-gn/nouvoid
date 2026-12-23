<?php

namespace App\Modules\Governance;

use App\Models\User;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Decision;
use Illuminate\Database\Eloquent\Builder;

/**
 * Siapa mengajukan dan memutus banding. Peninjau tidak pernah pengambil keputusan awal:
 * pencabutan mitra dan keputusan regional ditinjau ketua pusat, keputusan pusat oleh dewan pengawas.
 */
class AppealAccess
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public static function reviewerRole(Decision $decision): string
    {
        return $decision->type === 'pencabutan_mitra' || $decision->decider_level === 'regional' ? 'ketua_pusat' : 'dewan_pengawas';
    }

    /** @return list<string> */
    public function reviewerRoles(User $user): array
    {
        return $this->permissions->grants($user)
            ->filter(fn (array $g) => $g['permissions']->contains('permission', Permission::ReviewAppeals->value))
            ->map(fn (array $g) => $g['assignment']->position->role->code)->unique()->values()->all();
    }

    public function canReview(User $user, Decision $decision): bool
    {
        return in_array(self::reviewerRole($decision), $this->reviewerRoles($user), true);
    }

    /** Orang yang terkena, atau ketua organisasi yang menjadi subjek. */
    public function isAffected(User $user, Decision $decision): bool
    {
        return $decision->affected_user_id === $user->id
            || ($decision->subject_type === 'organizations' && in_array($decision->subject_id, $this->headOf($user), true));
    }

    public function canView(User $user, Decision $decision): bool
    {
        return $this->restrict(Decision::query()->whereKey($decision->id), $user)->exists();
    }

    public function restrict(Builder $query, User $user): Builder
    {
        $roles = $this->reviewerRoles($user);
        $recorder = $this->permissions->ownOrganizationIds($user, Permission::RecordDecisions);
        $heads = $this->headOf($user);
        $supreme = fn (Builder $q) => $q->where('type', 'pencabutan_mitra')->orWhere('decider_level', 'regional');

        return $query->where(fn (Builder $q) => $q->where('affected_user_id', $user->id)
            ->orWhereIn('organization_id', $recorder)
            ->orWhere(fn (Builder $s) => $s->where('subject_type', 'organizations')->whereIn('subject_id', $heads))
            ->when(in_array('ketua_pusat', $roles, true), fn (Builder $q) => $q->orWhere($supreme))
            ->when(in_array('dewan_pengawas', $roles, true), fn (Builder $q) => $q->orWhere(
                fn (Builder $n) => $n->where('type', '!=', 'pencabutan_mitra')->where('decider_level', 'nasional'))));
    }

    /** @return list<int> */
    private function headOf(User $user): array
    {
        return BoardAssignment::query()->effectiveOn(EffectivePermissions::today())->where('is_head', true)
            ->whereHas('memberProfile', fn ($q) => $q->where('user_id', $user->id))->pluck('organization_id')->all();
    }
}
