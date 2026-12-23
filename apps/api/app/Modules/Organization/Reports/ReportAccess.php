<?php

namespace App\Modules\Organization\Reports;

use App\Models\User;
use App\Modules\Events\Models\OrgReport;
use App\Modules\Finance\FinanceAccess;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keuangan terbuka untuk publik. Kegiatan dan kepengurusan: milik chapter hanya untuk anggota chapter itu
 * dan pengurus pusat; milik regional dan pusat untuk semua anggota dan pengurus.
 */
class ReportAccess
{
    public function __construct(private readonly EffectivePermissions $permissions, private readonly FinanceAccess $finance) {}

    public function canCompose(?User $user, Organization $organization, string $kind): bool
    {
        if ($user === null) {
            return false;
        }

        return $kind === 'keuangan'
            ? $this->finance->canRecordCash($user, $organization)
            : $this->permissions->allows($user, Permission::PublishReports, $organization);
    }

    public function visibilityFor(Organization $organization, string $kind): string
    {
        if ($kind === 'keuangan') {
            return 'publik';
        }

        return $organization->type === OrganizationType::Chapter ? 'organisasi' : 'anggota';
    }

    public function canView(?User $user, OrgReport $report): bool
    {
        if ($report->status === 'draf') {
            return $this->canCompose($user, $report->organization, $report->kind);
        }

        return $this->restrict(OrgReport::query()->whereKey($report->id), $user)->exists()
            || $this->canCompose($user, $report->organization, $report->kind);
    }

    /** Membatasi query laporan terbit pada yang boleh dibaca user ini. */
    public function restrict(Builder $query, ?User $user): Builder
    {
        $profile = $user?->memberProfile;
        $member = $profile?->status === MemberStatus::Active;
        $grants = $user === null ? collect() : $this->permissions->officerGrants($user);
        $central = $grants->contains(fn (array $g) => $g['assignment']->organization->type === OrganizationType::National);
        $chapter = $member ? $profile->activeMembership?->organization_id : null;

        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $public) => $public->where('visibility', 'publik')
                ->whereIn('organization_id', Organization::query()->publiclyVisible()->select('id')))
            ->when($member || $grants->isNotEmpty(), fn (Builder $q) => $q->orWhere('visibility', 'anggota'))
            ->when($central, fn (Builder $q) => $q->orWhere('visibility', 'organisasi'))
            ->when($chapter, fn (Builder $q) => $q->orWhere(fn (Builder $own) => $own
                ->where('visibility', 'organisasi')->where('organization_id', $chapter))));
    }
}
