<?php

namespace App\Modules\Events;

use App\Models\User;
use App\Modules\Events\Models\EventCommittee;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Models\Organization;

/** Peran panitia yang berlaku sekarang: anggota masih aktif dan organisasi penyelenggara berjalan. */
class CommitteeRoles
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public function of(User $user, int $eventId, Organization $organizer): ?string
    {
        if (! $this->isOpen($organizer)) {
            return null;
        }

        return EventCommittee::query()->where('event_id', $eventId)->whereNull('removed_at')
            ->whereHas('memberProfile', fn ($q) => $q->where('user_id', $user->id)->where('status', 'aktif'))
            ->value('role');
    }

    /** Organisasi ditangguhkan, nonaktif, atau menunggak: fitur event pengelola dan kasnya tertutup. */
    public function isOpen(Organization $organization): bool
    {
        return $this->permissions->isRunning($organization) && $organization->status !== OrganizationStatus::Arrears;
    }
}
