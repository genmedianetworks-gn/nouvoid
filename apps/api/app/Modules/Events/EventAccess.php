<?php

namespace App\Modules\Events;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Finance\FinanceAccess;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;

/**
 * Siapa boleh apa pada sebuah event. Dihitung dari penugasan pengurus, peran panitia,
 * dan izin kas organisasi penyelenggara; tidak membaca apa pun kiriman client.
 */
class EventAccess
{
    public function __construct(
        private readonly EffectivePermissions $permissions,
        private readonly FinanceAccess $finance,
        private readonly CommitteeRoles $committee,
    ) {}

    public function role(?User $user, Event $event): ?string
    {
        return $user === null ? null : $this->committee->of($user, $event->id, $event->organization);
    }

    public function canCreate(User $user, Organization $organization): bool
    {
        return $this->committee->isOpen($organization)
            && $this->permissions->allows($user, Permission::ManageEvents, $organization);
    }

    /** Buat, buka, batalkan, dan mengangkat ketua serta bendahara panitia. */
    public function canManage(?User $user, Event $event): bool
    {
        return $user !== null && $this->canCreate($user, $event->organization);
    }

    /** Ubah, jalankan, selesaikan. */
    public function canEdit(?User $user, Event $event): bool
    {
        return $this->canManage($user, $event) || $this->role($user, $event) === 'ketua_panitia';
    }

    public function canAppoint(User $user, Event $event, string $role): bool
    {
        return $this->canManage($user, $event) || ($role === 'seksi' && $this->role($user, $event) === 'ketua_panitia');
    }

    /** Bendahara penyelenggara: pemegang izin kas organisasi penyelenggara. */
    public function isOrgTreasurer(?User $user, Event $event): bool
    {
        return $user !== null && $this->committee->isOpen($event->organization)
            && $this->finance->canRecordCash($user, $event->organization);
    }

    public function canBudget(?User $user, Event $event): bool
    {
        return $this->canManage($user, $event) || $this->isOrgTreasurer($user, $event)
            || in_array($this->role($user, $event), ['ketua_panitia', 'bendahara'], true);
    }

    /** Daftar peserta dan check-in. */
    public function canAttend(?User $user, Event $event): bool
    {
        return $this->canManage($user, $event) || $this->role($user, $event) !== null;
    }

    /** Pihak penyelenggara: boleh melihat draf. */
    public function isInsider(?User $user, Event $event): bool
    {
        return $this->canAttend($user, $event) || $this->isOrgTreasurer($user, $event);
    }

    public function canView(?User $user, Event $event): bool
    {
        return ($event->status !== 'draf' && $event->organization->isPubliclyVisible()) || $this->isInsider($user, $event);
    }

    public function canViewCash(?User $user, Event $event): bool
    {
        return $user !== null && ($this->finance->canViewBook($user, $event->organization)
            || in_array($this->role($user, $event), ['ketua_panitia', 'bendahara'], true));
    }

    /** Catat pemasukan manual, bayar pengeluaran. */
    public function canHandleCash(?User $user, Event $event): bool
    {
        return $this->isOrgTreasurer($user, $event) || $this->role($user, $event) === 'bendahara';
    }

    /**
     * Chapter mencatat langsung, jadi mengajukan sama dengan membayar. Pusat dan regional lewat voting:
     * pengurus mana pun, serta ketua dan bendahara panitia.
     */
    public function canSubmitExpense(User $user, Event $event): bool
    {
        if ($event->organization->type === OrganizationType::Chapter) {
            return $this->canHandleCash($user, $event);
        }

        return $this->finance->canSubmit($user, $event->organization)
            || in_array($this->role($user, $event), ['ketua_panitia', 'bendahara'], true);
    }

    /** Versi penuh laporan memuat nama peserta. */
    public function canViewFullReport(?User $user, Event $event): bool
    {
        if ($user === null) {
            return false;
        }
        if ($this->isInsider($user, $event) || $this->finance->isOfficer($user, $event->organization)) {
            return true;
        }
        if ($event->organization->type !== OrganizationType::Chapter) {
            return false;
        }
        $member = $user->memberProfile;

        // Laporan chapter versi penuh: anggota chapter itu dan pengurus pusat.
        return ($member !== null && $member->status->value === 'aktif'
                && $member->activeMembership?->organization_id === $event->organization_id)
            || $this->finance->isOfficer($user, Organization::national());
    }
}
