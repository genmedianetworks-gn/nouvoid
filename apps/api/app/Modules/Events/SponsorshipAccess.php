<?php

namespace App\Modules\Events;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Finance\FinanceAccess;
use App\Modules\Governance\Ability;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\InterimRights;
use App\Modules\Organization\Models\Organization;

/** Siapa boleh apa pada sponsorship, tiket, pengembalian, dan sisa dana. */
class SponsorshipAccess
{
    public function __construct(
        private readonly EventAccess $events,
        private readonly FinanceAccess $finance,
        private readonly EffectivePermissions $permissions,
        private readonly InterimRights $interim,
    ) {}

    /** Panitia dan bendahara mencatat; ketua organisasi yang menyetujui. */
    public function canRecord(User $user, Event $event): bool
    {
        return $this->events->canEdit($user, $event) || $this->events->canHandleCash($user, $event);
    }

    public function canListAll(User $user, Event $event): bool
    {
        return $this->events->isInsider($user, $event) || $this->isOfficial($user, $event);
    }

    /** Pengurus penyelenggara atau pengurus pusat. */
    public function isOfficial(User $user, Event $event): bool
    {
        return $this->finance->isOfficer($user, $event->organization)
            || $this->finance->isOfficer($user, Organization::national());
    }

    public function isSponsor(?User $user, Sponsorship $sponsorship): bool
    {
        return $user !== null && $sponsorship->sponsor_user_id === $user->id;
    }

    /** Perjanjian: hanya pengurus penyelenggara, pengurus pusat, dan sponsor bersangkutan. */
    public function canViewAgreement(User $user, Sponsorship $sponsorship): bool
    {
        return $this->isSponsor($user, $sponsorship) || $this->isOfficial($user, $sponsorship->event);
    }

    public function canView(User $user, Sponsorship $sponsorship): bool
    {
        return $this->isSponsor($user, $sponsorship) || $this->canListAll($user, $sponsorship->event);
    }

    public function canLink(User $user, Event $event): bool
    {
        return $this->events->canManage($user, $event) || $this->events->isOrgTreasurer($user, $event);
    }

    public function canRefund(User $user, Event $event): bool
    {
        return $this->events->canHandleCash($user, $event)
            || $this->interim->can($user, Ability::RecordEventRefund, $event->organization);
    }

    public function canApprovePaid(User $user, Event $event): bool
    {
        return $this->permissions->allows($user, Permission::ApprovePaidEvents, $event->organization);
    }
}
