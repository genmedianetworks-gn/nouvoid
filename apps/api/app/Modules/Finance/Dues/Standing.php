<?php

namespace App\Modules\Finance\Dues;

use App\Modules\Finance\Dues\Models\Due;
use App\Modules\Finance\Dues\Models\MembershipRenewal;
use App\Modules\Finance\Dues\Models\OrgSubscription;
use App\Modules\Finance\Dues\Models\PrivaterRenewal;
use App\Modules\Finance\Dues\Models\RegionalDue;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Membership\Enums\MemberType;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\OrgMember;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Satu-satunya tempat status organisasi dan anggota berubah karena iuran. */
class Standing
{
    public function __construct(private readonly Deadlines $deadlines) {}

    /** @return class-string<Due>|null */
    public static function dueModel(Organization $organization): ?string
    {
        return match ($organization->type) {
            OrganizationType::Chapter => OrgSubscription::class,
            OrganizationType::Regional => RegionalDue::class,
            default => null,
        };
    }

    /** Hak memilih chapter. Dihitung langsung, jadi tidak bergantung pada scheduler. Iuran anggota tidak dibaca. */
    public function hasVotingRight(Organization $chapter): bool
    {
        return $chapter->type === OrganizationType::Chapter
            && in_array($chapter->status, [OrganizationStatus::Active, OrganizationStatus::Arrears], true)
            && ! OrgSubscription::query()->where('organization_id', $chapter->id)->whereIn('status', Due::OPEN)->get()
                ->contains(fn (OrgSubscription $due) => $this->deadlines->overdue($due->invoice, $due->due_at));
    }

    /** Menandai satu iuran yang lewat tenggat. Invoice dikunci lebih dulu, sama dengan unggah bukti. */
    public function markOverdue(Due $due): bool
    {
        return DB::transaction(function () use ($due) {
            $invoice = $due->invoice()->lockForUpdate()->first();
            $due = $due->newQuery()->lockForUpdate()->findOrFail($due->getKey());

            if ($due->status !== 'belum_bayar' || ! $this->deadlines->overdue($invoice, $due->due_at)) {
                return false;
            }

            $before = $due->attributesToArray();
            $due->update(['status' => 'menunggak']);
            AuditLog::record(null, 'dues.overdue', $due, $due->organization_id, $before);

            return true;
        });
    }

    /**
     * Unggahan yang dimulai sebelum tenggat tetapi tersimpan sesudah penandaan tetap tepat waktu,
     * jadi tandanya dicabut.
     */
    public function clearIfOnTime(Due $due): bool
    {
        return DB::transaction(function () use ($due) {
            $invoice = $due->invoice()->lockForUpdate()->first();
            $due = $due->newQuery()->lockForUpdate()->findOrFail($due->getKey());

            if ($due->status !== 'menunggak' || $this->deadlines->overdue($invoice, $due->due_at)) {
                return false;
            }

            $before = $due->attributesToArray();
            $due->update(['status' => 'belum_bayar']);
            AuditLog::record(null, 'dues.on_time', $due, $due->organization_id, $before);

            return true;
        });
    }

    public function refreshOrganization(int $organizationId): void
    {
        DB::transaction(function () use ($organizationId) {
            $organization = Organization::query()->lockForUpdate()->findOrFail($organizationId);
            $model = self::dueModel($organization);
            // Hanya status aktif, atau yang dibatasi karena iuran, yang boleh diubah di sini.
            if ($model === null || ($organization->status_source !== 'iuran' && $organization->status !== OrganizationStatus::Active)) {
                return;
            }

            $overdue = $model::query()->where('organization_id', $organization->id)->where('status', 'menunggak')
                ->orderBy('due_at')->get();
            $status = match (true) {
                $overdue->isEmpty() => OrganizationStatus::Active,
                $organization->type === OrganizationType::Regional
                    && $overdue->count() >= RuleSetting::int('dues.regional_suspend_after') => OrganizationStatus::Suspended,
                default => OrganizationStatus::Arrears,
            };
            // Alasan tidak pernah memuat nominal.
            $reason = $overdue->isEmpty() ? null : sprintf(
                '%s periode %s belum dibayar. Unggah bukti bayar untuk memulihkan status.',
                $organization->type === OrganizationType::Chapter ? 'Registrasi ulang tahunan' : 'Iuran bulanan',
                $overdue->map->periodLabel()->implode(', '),
            );

            if ($organization->status === $status && $organization->status_reason === $reason) {
                return;
            }

            $before = $organization->attributesToArray();
            $organization->update([
                'status' => $status, 'status_reason' => $reason,
                'status_source' => $overdue->isEmpty() ? null : 'iuran',
            ]);
            AuditLog::record(null, 'organization.dues_status', $organization, $organization->id, $before);
        });
    }

    /** Batas akhir privater: paid_until ditambah toleransi, sampai akhir hari WIB. */
    public function privaterLimit(OrgMember $membership): ?CarbonImmutable
    {
        return $membership->paid_until === null ? null
            : CarbonImmutable::parse($membership->paid_until->toDateString(), 'Asia/Jakarta')
                ->addDays(RuleSetting::int('dues.privater_grace_days'))->endOfDay()->startOfSecond();
    }

    public function refreshPrivater(int $memberProfileId): void
    {
        DB::transaction(function () use ($memberProfileId) {
            $member = MemberProfile::query()->lockForUpdate()->findOrFail($memberProfileId);
            $suspendedByDues = $member->status === MemberStatus::Suspended && $member->status_source === 'iuran';
            if ($member->type !== MemberType::Privater || ($member->status !== MemberStatus::Active && ! $suspendedByDues)) {
                return;
            }

            $membership = $member->activeMembership()->first();
            $limit = $membership ? $this->privaterLimit($membership) : null;
            if ($limit === null) {
                return;
            }

            $overdue = now()->greaterThan($limit) && $membership->paid_until->toDateString() < EffectivePermissions::today()
                && ! PrivaterRenewal::query()->where('org_member_id', $membership->id)->whereNull('covers_to')->with('invoice')->get()
                    ->contains(function (PrivaterRenewal $renewal) use ($limit) {
                        $deadline = $this->deadlines->effective($renewal->invoice, $limit);

                        return $renewal->invoice?->status->isOpen()
                            && (now()->lessThanOrEqualTo($deadline) && $renewal->invoice->payments()->where('created_at', '<=', $limit)->exists()
                                || $this->deadlines->covered($renewal->invoice, $deadline));
                    });

            if ($overdue === $suspendedByDues) {
                return;
            }

            $before = $member->attributesToArray();
            $member->forceFill([
                'status' => $overdue ? MemberStatus::Suspended : MemberStatus::Active,
                'status_source' => $overdue ? 'iuran' : null,
            ])->save();
            AuditLog::record(null, $overdue ? 'member.suspended' : 'member.restored', $member, $membership->organization_id, $before);
        });
    }

    /**
     * Fitur anggota terkunci: privater yang ditangguhkan, atau iuran wajib lewat tenggat di chapter
     * yang memilih mengunci. Status anggota chapter tidak diubah agar jabatannya tidak ikut gugur.
     */
    public function isLocked(MemberProfile $member): bool
    {
        if ($member->status === MemberStatus::Suspended) {
            return true;
        }
        $chapter = $member->activeMembership()->value('organization_id');

        return $chapter !== null && MembershipRenewal::query()->where('member_profile_id', $member->id)
            ->where('organization_id', $chapter)->where('status', 'kedaluwarsa')->where('arrears_effect', 'kunci_fitur')->exists();
    }
}
