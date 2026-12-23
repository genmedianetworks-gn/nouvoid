<?php

namespace App\Modules\Finance;

use App\Models\User;
use App\Modules\Events\CommitteeRoles;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\Votable;
use App\Modules\Governance\Ability;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\InterimRights;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Collection;

/**
 * Siapa boleh melihat dan menggerakkan kas sebuah organisasi. Semua dari penugasan
 * yang berlaku hari ini di organisasi itu sendiri; organisasi yang tidak berjalan tidak punya akses.
 */
class FinanceAccess
{
    public function __construct(
        private readonly EffectivePermissions $permissions,
        private readonly CommitteeRoles $committee,
        private readonly InterimRights $interim,
    ) {}

    /** Peran panitia pada event pemilik kas pengeluaran itu; null bila bukan pengeluaran event. */
    private function committeeRole(User $user, Votable $request): ?string
    {
        $eventId = $request instanceof Expense ? $request->account->event_id : null;

        return $eventId === null ? null : $this->committee->of($user, $eventId, $request->organization);
    }

    /** Bendahara organisasi, atau bendahara panitia untuk pengeluaran event-nya. */
    public function canPay(User $user, Expense $expense): bool
    {
        return $this->canRecordCash($user, $expense->organization) || $this->committeeRole($user, $expense) === 'bendahara'
            || $this->canSettle($user, $expense);
    }

    /** Pengurus sementara hanya membayar yang sudah disetujui sebelum masa sementara dimulai. */
    private function canSettle(User $user, Expense $expense): bool
    {
        if (! $this->interim->can($user, Ability::PayApprovedExpense, $expense->organization) || $expense->decided_at === null) {
            return false;
        }
        $since = $this->interim->since($expense->organization);

        return $since !== null && $expense->decided_at->lessThanOrEqualTo($since);
    }

    /** Penugasan berlaku milik user di organisasi itu. */
    private function grants(User $user, Organization $organization): Collection
    {
        // Organisasi menunggak: buku kas dan pengajuan ikut ditutup.
        if (! $this->permissions->isRunning($organization) || $organization->status === OrganizationStatus::Arrears) {
            return collect();
        }

        return $this->permissions->officerGrants($user)
            ->filter(fn (array $grant) => $grant['assignment']->organization_id === $organization->id);
    }

    public function isOfficer(User $user, Organization $organization): bool
    {
        return $this->grants($user, $organization)->isNotEmpty();
    }

    public function isHead(User $user, Organization $organization): bool
    {
        return $this->grants($user, $organization)->contains(fn (array $grant) => $grant['assignment']->is_head);
    }

    public function canRecordCash(User $user, Organization $organization): bool
    {
        return $this->permissions->isRunning($organization)
            && $this->permissions->allows($user, Permission::RecordCash, $organization);
    }

    /** Pengurus inti dan bendahara organisasi itu. */
    public function canViewBook(User $user, Organization $organization): bool
    {
        return $this->canRecordCash($user, $organization)
            || $this->grants($user, $organization)->contains(fn (array $grant) => $grant['assignment']->position->level === 'inti')
            || $this->interim->can($user, Ability::ViewBook, $organization);
    }

    /** Chapter mencatat langsung, jadi hanya bendaharanya. */
    public function canSubmit(User $user, Organization $organization): bool
    {
        return $organization->type === OrganizationType::Chapter
            ? $this->canRecordCash($user, $organization)
            : $this->isOfficer($user, $organization);
    }

    public function canViewRequest(User $user, Votable $request): bool
    {
        $organization = $request->organization;

        return $this->canViewBook($user, $organization)
            || in_array($this->committeeRole($user, $request), ['ketua_panitia', 'bendahara'], true)
            || ($this->isOfficer($user, $organization)
            && ($request->submitter_user_id === $user->id || $request->approvals()->where('user_id', $user->id)->exists()));
    }
}
