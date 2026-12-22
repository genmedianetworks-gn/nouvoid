<?php

namespace App\Modules\Partners\Actions;

use App\Models\User;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\RatingDowngrade;
use App\Modules\Partners\PartnerAccess;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Penurunan satu tingkat karena rating. Ambangnya ada di rule_settings. */
class Ratings
{
    public function __construct(private readonly PartnerAccess $access) {}

    public function evaluate(): int
    {
        $proposed = 0;
        foreach (Partner::query()->where('status', 'lolos')->get() as $partner) {
            $current = $partner->current();
            if ($current === null || $current->package->rank <= 1
                || RatingDowngrade::query()->where('partner_id', $partner->id)->whereIn('status', RatingDowngrade::OPEN)->exists()) {
                continue;
            }
            $figures = $this->figures($partner);
            if ($figures === null) {
                continue;
            }
            $downgrade = RatingDowngrade::query()->create([
                'partner_id' => $partner->id, 'subscription_id' => $current->id, 'from_rank' => $current->package->rank,
                'figures' => $figures, 'appeal_deadline_at' => now()->addDays(RuleSetting::int('partners.rating.appeal_days')),
            ]);
            AuditLog::record(null, 'partner_rating.proposed', $downgrade);
            $proposed++;
        }

        // Lewat masa banding tanpa banding: berlaku.
        RatingDowngrade::query()->where('status', 'diusulkan')->where('appeal_deadline_at', '<', now())->get()
            ->each(function (RatingDowngrade $downgrade) {
                $downgrade->update(['status' => 'berlaku']);
                AuditLog::record(null, 'partner_rating.applied', $downgrade);
            });

        return $proposed;
    }

    /** Rata-rata enam bulan di bawah ambang pada tiap akhir dari tiga bulan terakhir; null bila tidak memenuhi. */
    public function figures(Partner $partner): ?array
    {
        $window = RuleSetting::int('partners.rating.window_months');
        $thisMonth = CarbonImmutable::now('Asia/Jakarta')->startOfMonth();
        $figures = [];

        for ($back = 0; $back < RuleSetting::int('partners.rating.consecutive_months'); $back++) {
            $end = $thisMonth->subMonths($back);
            $counted = $this->counted($partner, $end->subMonths($window), $end);
            $average = $counted->avg('rating');
            if ($counted->count() < RuleSetting::int('partners.rating.min_reviews')
                || $average * 10 >= RuleSetting::int('partners.rating.threshold_tenths')) {
                return null;
            }
            $figures[] = ['until' => $end->toDateString(), 'reviews' => $counted->count(), 'average' => round($average, 2)];
        }

        return $figures;
    }

    public function appeal(User $user, Partner $partner, string $reason): RatingDowngrade
    {
        $this->access->requireOwner($user, $partner);

        return DB::transaction(function () use ($user, $partner, $reason) {
            $downgrade = RatingDowngrade::query()->where('partner_id', $partner->id)->where('status', 'diusulkan')->lockForUpdate()->first();
            if ($downgrade === null || $downgrade->appeal_deadline_at->isPast()) {
                throw new DomainError('nothing_to_appeal', 'Tidak ada penurunan yang bisa dibanding.', 409);
            }
            $downgrade->update(['status' => 'banding', 'appeal_reason' => $reason]);
            AuditLog::record($user, 'partner_rating.appealed', $downgrade);

            return $downgrade;
        });
    }

    public function decide(User $reviewer, RatingDowngrade $downgrade, bool $uphold): RatingDowngrade
    {
        $this->access->requireStaff($reviewer, Permission::RevokePartners, $downgrade->partner);

        return DB::transaction(function () use ($reviewer, $downgrade, $uphold) {
            $downgrade = RatingDowngrade::query()->lockForUpdate()->findOrFail($downgrade->id);
            if ($downgrade->status !== 'banding') {
                throw new DomainError('already_decided', 'Tidak sedang menunggu keputusan banding.', 409);
            }
            $before = $downgrade->attributesToArray();
            $downgrade->update(['status' => $uphold ? 'berlaku' : 'dibatalkan', 'decided_by' => $reviewer->id, 'decided_at' => now()]);
            AuditLog::record($reviewer, 'partner_rating.decided', $downgrade, null, $before);

            return $downgrade;
        });
    }

    /** Tidak dihitung: sedang dilaporkan, akun berusia kurang dari 30 hari, atau pihak yang terhubung. */
    private function counted(Partner $partner, CarbonImmutable $from, CarbonImmutable $until)
    {
        $age = RuleSetting::int('partners.rating.account_age_days');

        return DB::table('partner_reviews as r')
            ->join('member_profiles as m', 'm.id', '=', 'r.member_profile_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('r.partner_id', $partner->id)->where('r.status', 'terbit')
            ->where('r.created_at', '>=', $from->utc())->where('r.created_at', '<', $until->utc())
            ->whereRaw('u.created_at <= r.created_at - make_interval(days => ?)', [$age])
            ->where('u.id', '!=', $partner->owner_user_id)
            ->whereNotIn('r.member_profile_id', DB::table('partner_connected_members')->where('partner_id', $partner->id)->select('member_profile_id'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('content_reports as c')->whereColumn('c.target_id', 'r.id')
                ->where('c.target_type', 'ulasan')->whereIn('c.status', ['baru', 'ditinjau']))
            ->get(['r.rating']);
    }
}
