<?php

namespace App\Modules\Membership;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Membership\Models\ChapterRegistration;
use App\Modules\Membership\Models\MemberRegistration;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Collection;

/** Siapa boleh melihat dan memutuskan registrasi. Semua dari objek dan penugasan yang berlaku hari ini. */
class RegistrationAccess
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public function canDecideMember(User $user, MemberRegistration $registration): bool
    {
        return $this->permissions->allows($user, Permission::DecideMemberRegistrations, $registration->organization);
    }

    public function canViewMember(User $user, MemberRegistration $registration): bool
    {
        return $registration->user_id === $user->id || $this->canDecideMember($user, $registration);
    }

    public function canScreen(User $user, ChapterRegistration $registration): bool
    {
        return $this->permissions->allows($user, Permission::ScreenChapterRegistrations, $registration->regional);
    }

    public function canModerate(User $user): bool
    {
        return $this->permissions->allows($user, Permission::ModerateChapterRegistrations, Organization::national());
    }

    /**
     * Sekaligus daftar orang yang boleh melihat nominalnya: pendaftar, pengurus pusat,
     * pengurus regional penerima, dan ketua chapter yang terbentuk.
     */
    public function canViewChapter(User $user, ChapterRegistration $registration): bool
    {
        if ($registration->user_id === $user->id) {
            return true;
        }

        return $this->officerships($user)->contains(fn (array $grant) => $grant['assignment']->organization->type === OrganizationType::National
            || $grant['assignment']->organization_id === $registration->regional_id
            || ($grant['assignment']->is_head && $grant['assignment']->organization_id === $registration->organization_id));
    }

    /**
     * Antrean chapter: null berarti semua (pengurus pusat), selain itu regional tempat user menjadi pengurus.
     *
     * @return list<int>|null
     */
    public function queueRegionalIds(User $user): ?array
    {
        $organizations = $this->officerships($user)->map(fn (array $grant) => $grant['assignment']->organization);

        if ($organizations->contains(fn (Organization $o) => $o->type === OrganizationType::National)) {
            return null;
        }

        return $organizations->where('type', OrganizationType::Regional)->pluck('id')->unique()->values()->all();
    }

    private function officerships(User $user): Collection
    {
        return $this->permissions->officerGrants($user)
            ->filter(fn (array $grant) => $this->permissions->isRunning($grant['assignment']->organization));
    }
}
