<?php

namespace App\Modules\Finance\Dues\Actions;

use App\Models\User;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Dues\Models\MembershipRenewal;
use App\Modules\Finance\Dues\Models\OrgSubscription;
use App\Modules\Finance\Dues\Models\RegionalDue;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\FeeSchedule;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Membership\Models\OrgMember;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Membuat tagihan yang belum ada untuk periode berjalan. Aman diulang: constraint unik
 * per periode membuat panggilan kedua, termasuk yang bersamaan, tidak membuat apa pun.
 */
class GenerateDues
{
    public const TYPES = ['chapter', 'regional', 'member'];

    public function __construct(private readonly IssueInvoice $invoices) {}

    /**
     * $period: tahun untuk chapter dan member, YYYY-MM untuk regional. Kosong berarti periode berjalan.
     *
     * @return array{type: string, period: string, created: int, skipped: list<array{organization_id: int, reason: string}>}
     */
    public function handle(string $type, ?string $period = null, ?User $actor = null): array
    {
        $current = $this->currentPeriod($type);
        $period ??= $current;
        // Periode yang belum waktunya terbit ditolak.
        if ($period > $current) {
            throw new DomainError('period_not_open', 'Tagihan periode itu belum waktunya terbit.');
        }

        $result = ['type' => $type, 'period' => $period, 'created' => 0, 'skipped' => []];
        match ($type) {
            'chapter' => $this->chapters((int) $period, $actor, $result),
            'regional' => $this->regionals($period, $actor, $result),
            'member' => $this->members((int) $period, $actor, $result),
        };

        return $result;
    }

    public function currentPeriod(string $type): string
    {
        $today = CarbonImmutable::now('Asia/Jakarta');

        return match ($type) {
            // Terbit 1 November untuk tahun berikutnya.
            'chapter' => (string) ($today->format('m-d') >= RuleSetting::string('dues.chapter_issue_on') ? $today->year + 1 : $today->year),
            'regional' => $today->format('Y-m'),
            'member' => (string) ($today->format('m-d') >= RuleSetting::string('dues.member_issue_on') ? $today->year : $today->year - 1),
        };
    }

    private function chapters(int $year, ?User $actor, array &$result): void
    {
        $national = Organization::national();
        $schedule = FeeSchedule::current($national, InvoicePurpose::ChapterAnnualDue);
        $due = $this->dueDate(CarbonImmutable::parse($year.'-'.RuleSetting::string('dues.chapter_due_on'), 'Asia/Jakarta'));

        // Chapter baru mulai ditagih tahun berikutnya.
        foreach ($this->payers(OrganizationType::Chapter, CarbonImmutable::create($year, 1, 1, 0, 0, 0, 'Asia/Jakarta')) as $chapter) {
            $this->issue($result, $chapter->id, function () use ($chapter, $year, $schedule, $due, $actor) {
                return $this->create(OrgSubscription::class, ['organization_id' => $chapter->id, 'period_year' => $year], $schedule, $due,
                    fn (Model $row) => $this->invoices->handle($chapter->parent, $chapter, InvoicePurpose::ChapterAnnualDue, 'org_subscriptions',
                        $row->getKey(), "dues-chapter-{$chapter->id}-{$year}", actor: $actor, schedule: $schedule, dueAt: $due));
            });
        }
    }

    private function regionals(string $month, ?User $actor, array &$result): void
    {
        $national = Organization::national();
        $first = CarbonImmutable::parse($month.'-01', 'Asia/Jakarta');
        $due = $this->dueDate($first->day(RuleSetting::int('dues.regional_due_day')));

        foreach ($this->payers(OrganizationType::Regional) as $regional) {
            $schedule = FeeSchedule::current($national, InvoicePurpose::RegionalMonthlyDue, $regional);
            $this->issue($result, $regional->id, function () use ($national, $regional, $month, $first, $schedule, $due, $actor) {
                return $this->create(RegionalDue::class, ['organization_id' => $regional->id, 'period_month' => $first->toDateString()], $schedule, $due,
                    fn (Model $row) => $this->invoices->handle($national, $regional, InvoicePurpose::RegionalMonthlyDue, 'regional_dues',
                        $row->getKey(), "dues-regional-{$regional->id}-{$month}", actor: $actor, schedule: $schedule, dueAt: $due));
            });
        }
    }

    private function members(int $year, ?User $actor, array &$result): void
    {
        $issuedOn = CarbonImmutable::parse($year.'-'.RuleSetting::string('dues.member_issue_on'), 'Asia/Jakarta');

        foreach ($this->payers(OrganizationType::Chapter) as $chapter) {
            $schedule = FeeSchedule::current($chapter, InvoicePurpose::Renewal);
            if ($schedule === null || ! $schedule->is_mandatory) {
                continue;
            }
            $due = $this->dueDate($issuedOn->addDays($schedule->due_days ?? RuleSetting::int('invoice.default_due_days')));

            // Anggota baru sudah membayar registrasi; iurannya mulai tahun berikutnya.
            $members = OrgMember::query()->where('organization_id', $chapter->id)->whereNull('left_at')
                ->where('joined_at', '<', "{$year}-01-01")->with('memberProfile')->orderBy('id')->get();
            foreach ($members as $membership) {
                $member = $membership->memberProfile;
                $this->issue($result, $chapter->id, function () use ($chapter, $member, $year, $schedule, $due, $actor) {
                    return $this->create(MembershipRenewal::class,
                        ['member_profile_id' => $member->id, 'organization_id' => $chapter->id, 'period_year' => $year], $schedule, $due,
                        fn (Model $row) => $this->invoices->handle($chapter, $member, InvoicePurpose::Renewal, 'membership_renewals',
                            $row->getKey(), "dues-member-{$member->id}-{$chapter->id}-{$year}", actor: $actor, schedule: $schedule, dueAt: $due),
                        ['arrears_effect' => $schedule->arrears_effect]);
                });
            }
        }
    }

    /** Organisasi yang berjalan, atau yang ditangguhkan karena iuran. */
    private function payers(OrganizationType $type, ?CarbonImmutable $createdBefore = null): Collection
    {
        return Organization::query()->where('type', $type)
            ->where(fn ($q) => $q->whereIn('status', ['aktif', 'menunggak'])->orWhere('status_source', 'iuran'))
            ->when($createdBefore, fn ($q) => $q->where('created_at', '<', $createdBefore))
            ->with('parent')->orderBy('id')->get();
    }

    /** Terbit terlambat (server sempat mati) tetap memberi waktu membayar. */
    private function dueDate(CarbonImmutable $scheduled): CarbonImmutable
    {
        $floor = CarbonImmutable::now('Asia/Jakarta')->addDays(RuleSetting::int('dues.late_issue_min_days'));

        return $scheduled->max($floor)->endOfDay()->startOfSecond();
    }

    private function create(string $model, array $period, ?FeeSchedule $schedule, CarbonImmutable $due, callable $invoice, array $extra = []): bool
    {
        if ($schedule === null) {
            // Periode yang sudah punya tagihan tidak perlu tarif.
            if ($model::query()->where($period)->exists()) {
                return false;
            }
            throw new DomainError('fee_not_set', 'Tarif untuk tagihan ini belum diatur.');
        }

        return DB::transaction(function () use ($model, $period, $schedule, $due, $invoice, $extra) {
            $now = now();
            $inserted = $model::query()->insertOrIgnore($period + $extra + [
                'fee_schedule_id' => $schedule->id, 'amount' => $schedule->amount, 'due_at' => $due->utc(),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($inserted === 0) {
                return false;
            }
            $row = $model::query()->where($period)->sole();
            $row->update(['invoice_id' => $invoice($row)->id]);

            return true;
        });
    }

    /** Satu organisasi yang belum lengkap datanya tidak menghentikan yang lain. */
    private function issue(array &$result, int $organizationId, callable $create): void
    {
        try {
            $result['created'] += $create() ? 1 : 0;
        } catch (DomainError $e) {
            $result['skipped'][] = ['organization_id' => $organizationId, 'reason' => $e->errorCode];
        }
    }
}
