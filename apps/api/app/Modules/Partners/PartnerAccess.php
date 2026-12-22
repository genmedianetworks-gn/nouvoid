<?php

namespace App\Modules\Partners;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Organization\Models\Organization;
use App\Modules\Partners\Models\Partner;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Siapa pemilik, pemeriksa, dan pihak terhubung sebuah mitra. Selalu diturunkan dari data server. */
class PartnerAccess
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public function isOwner(?User $user, Partner $partner): bool
    {
        return $user !== null && $partner->owner_user_id === $user->id;
    }

    /** Objek milik orang lain dijawab 404. */
    public function requireOwner(User $user, Partner $partner): void
    {
        abort_unless($this->isOwner($user, $partner), 404);
    }

    public function requireNotRevoked(Partner $partner): void
    {
        if ($partner->status === 'dicabut') {
            throw new DomainError('partner_revoked', 'Mitra ini sudah dicabut pusat.', 409);
        }
    }

    public function hasNational(User $user, Permission $permission): bool
    {
        return $this->permissions->allows($user, $permission, Organization::national());
    }

    /** Divisi mitra pusat; tidak pernah atas usahanya sendiri. */
    public function requireStaff(User $user, Permission $permission, ?Partner $partner = null): void
    {
        abort_unless($this->hasNational($user, $permission), 403);
        if ($partner !== null && $partner->owner_user_id === $user->id) {
            throw new DomainError('self_review', 'Usaha sendiri harus diperiksa orang lain.', 403);
        }
    }

    /** @return list<int> regional yang boleh memberi masukan lokal */
    public function localRegionalIds(User $user): array
    {
        return $this->permissions->ownOrganizationIds($user, Permission::PartnerLocalInput);
    }

    /** Pemilik, anggota yang ditandai terhubung, atau akun dengan penugasan pengurus yang berlaku. */
    public function isConnected(User $user, Partner $partner): bool
    {
        return $partner->owner_user_id === $user->id
            || DB::table('partner_connected_members')->join('member_profiles', 'member_profiles.id', '=', 'partner_connected_members.member_profile_id')
                ->where('partner_id', $partner->id)->where('member_profiles.user_id', $user->id)->exists();
    }

    public function isOfficer(User $user): bool
    {
        return $this->permissions->grants($user)->isNotEmpty();
    }
}
