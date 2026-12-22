<?php

namespace App\Modules\Partners\Actions;

use App\Models\User;
use App\Modules\Community\Models\Listing;
use App\Modules\Content\MediaStorage;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Partners\Models\Highlight;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\PartnerAccess;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Highlight dan etalase profil, pemakaian manfaat, dan pengarsipan. */
class Profile
{
    public function __construct(private readonly PartnerAccess $access, private readonly MediaStorage $media) {}

    /** @param  list<UploadedFile>  $images */
    public function highlight(User $user, Partner $partner, string $title, array $images): Highlight
    {
        $this->requireFeature($user, $partner, 'highlights');
        $stored = array_map(fn (UploadedFile $image) => $this->media->store($user, $image, ucfirst($title))->id, $images);

        return DB::transaction(function () use ($user, $partner, $title, $stored) {
            $highlight = Highlight::query()->updateOrCreate(
                ['partner_id' => $partner->id, 'title' => $title],
                ['sort_order' => array_search($title, ['katalog', 'testimoni', 'promo'], true) + 1],
            );
            $this->media->attach($user, $highlight, $stored, 10);

            return $highlight;
        });
    }

    /** @param  list<int>  $listingIds */
    public function showcase(User $user, Partner $partner, string $name, array $listingIds): int
    {
        $this->requireFeature($user, $partner, 'showcases');
        if (Listing::query()->whereIn('id', $listingIds)->where('partner_id', $partner->id)->count() !== count(array_unique($listingIds))) {
            throw new DomainError('listing_not_owned', 'Etalase hanya untuk listing usaha ini.');
        }

        return DB::transaction(function () use ($partner, $name, $listingIds) {
            DB::table('partner_showcases')->insertOrIgnore(['partner_id' => $partner->id, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            $id = (int) DB::table('partner_showcases')->where('partner_id', $partner->id)->where('name', $name)->value('id');
            DB::table('partner_showcase_listings')->where('showcase_id', $id)->delete();
            DB::table('partner_showcase_listings')->insert(array_map(fn (int $listing) => ['showcase_id' => $id, 'listing_id' => $listing], array_values(array_unique($listingIds))));

            return $id;
        });
    }

    /** Liputan dan booth belum punya modul, jadi dicatat divisi mitra. */
    public function benefitUsage(User $user, Partner $partner, array $data): void
    {
        $this->access->requireStaff($user, Permission::ApprovePartnerMaterial, $partner);
        $subscription = $partner->current() ?? throw new DomainError('no_active_subscription', 'Mitra tidak sedang berlangganan.', 409);
        DB::table('partner_benefit_usage')->insert([
            'partner_id' => $partner->id, 'subscription_id' => $subscription->id, 'type' => $data['type'],
            'reference' => $data['reference'], 'used_on' => $data['used_on'], 'recorded_by' => $user->id,
            'value' => $data['type'] === 'liputan' ? (int) RuleSetting::int('partners.unit_price.liputan') : (int) ($data['value'] ?? 0),
        ]);
        AuditLog::record($user, 'partner.benefit_recorded', $partner);
    }

    /** Listing boleh diarsipkan admin setelah 90 hari sejak langganan berakhir. */
    public function archiveListings(User $user, Partner $partner): int
    {
        $this->access->requireStaff($user, Permission::ReviewPartnerDocuments, $partner);
        $ended = $partner->subscriptions()->whereNotNull('ends_at')->max('ends_at');
        $days = RuleSetting::int('partners.archive_after_days');
        if ($partner->current() !== null || $ended === null || now()->subDays($days)->lessThan(CarbonImmutable::parse($ended))) {
            throw new DomainError('archive_too_early', "Baru bisa diarsipkan {$days} hari setelah berakhir.", 409);
        }

        return DB::transaction(function () use ($user, $partner) {
            $count = Listing::query()->where('partner_id', $partner->id)->where('status', 'aktif')
                ->update(['status' => 'ditutup', 'closed_reason' => 'kedaluwarsa', 'closed_at' => now()]);
            $partner->update(['listings_archived_at' => now()]);
            AuditLog::record($user, 'partner.listings_archived', $partner);

            return $count;
        });
    }

    private function requireFeature(User $user, Partner $partner, string $feature): void
    {
        $this->access->requireOwner($user, $partner);
        $this->access->requireNotRevoked($partner);
        if (! $partner->benefit($feature)) {
            throw new DomainError('package_feature_unavailable', 'Fitur ini tidak ada di paket Anda.', 403);
        }
    }
}
