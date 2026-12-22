<?php

namespace App\Modules\Community\Actions;

use App\Models\User;
use App\Modules\Community\ForumAccess;
use App\Modules\Community\Models\Listing;
use App\Modules\Content\MediaStorage;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Moderation\ContentFilter;
use App\Modules\Organization\Models\Organization;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\PartnerAccess;
use App\Support\DomainError;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ListingActions
{
    private const FIELDS = ['category', 'title', 'description', 'price', 'condition', 'location', 'whatsapp'];

    public function __construct(
        private readonly ForumAccess $access,
        private readonly ContentFilter $filter,
        private readonly MediaStorage $media,
        private readonly PartnerAccess $partners,
    ) {}

    public function create(User $user, array $data, string $key): Listing
    {
        $member = $this->access->writer($user);

        return DB::transaction(function () use ($user, $member, $data, $key) {
            MemberProfile::query()->lockForUpdate()->findOrFail($member->id);

            $previous = Listing::query()->where('seller_user_id', $user->id)->where('idempotency_key', $key)->first();
            if ($previous !== null) {
                return $previous->title === $data['title'] && $previous->price === (int) $data['price']
                    ? $previous
                    : throw new DomainError('idempotency_conflict', 'Idempotency-Key sudah dipakai untuk kiriman lain.', 409);
            }

            $this->filter->check($data['title'], $data['description'], $data['location']);
            $this->requireUniqueTitle($user->id, null, $data['category'], $data['title']);

            $listing = Listing::query()->create(array_intersect_key($data, array_flip(self::FIELDS)) + [
                'seller_member_id' => $member->id, 'seller_user_id' => $user->id, 'organization_id' => $this->access->chapterOf($member),
                'expires_at' => $this->expiry(), 'idempotency_key' => $key,
            ]);
            $this->media->attach($user, $listing, $data['media_ids'] ?? [], RuleSetting::int('listing.max_photos'));

            return $listing;
        });
    }

    /** Listing atas nama usaha: batas jumlah dan foto mengikuti paket mitra. */
    public function createForPartner(User $user, Partner $partner, array $data, string $key): Listing
    {
        return DB::transaction(function () use ($user, $partner, $data, $key) {
            $partner = Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $this->partners->requireOwner($user, $partner);
            $this->partners->requireNotRevoked($partner);

            $previous = Listing::query()->where('seller_user_id', $user->id)->where('idempotency_key', $key)->first();
            if ($previous !== null) {
                return $previous->partner_id === $partner->id && $previous->title === $data['title']
                    ? $previous
                    : throw new DomainError('idempotency_conflict', 'Idempotency-Key sudah dipakai untuk kiriman lain.', 409);
            }

            $this->filter->check($data['title'], $data['description'], $data['location']);
            $this->requireUniqueTitle($user->id, $partner->id, $data['category'], $data['title']);
            $photos = $this->requirePartnerLimit($partner, count($data['media_ids'] ?? []), true);
            $member = $user->memberProfile()->first();

            $listing = Listing::query()->create(array_intersect_key($data, array_flip(self::FIELDS)) + [
                'partner_id' => $partner->id, 'seller_member_id' => $member?->id, 'seller_user_id' => $user->id,
                'organization_id' => ($member ? $this->access->chapterOf($member) : null) ?? Organization::national()->id,
                'expires_at' => $this->expiry(), 'idempotency_key' => $key,
            ]);
            $this->media->attach($user, $listing, $data['media_ids'] ?? [], $photos);

            return $listing;
        });
    }

    public function update(User $user, Listing $listing, array $data): Listing
    {
        $this->requireWriter($user, $listing);

        return $this->locked($user, $listing, function (Listing $listing) use ($user, $data) {
            $this->requireActive($listing);
            $this->requireShown($listing);
            $fields = array_intersect_key($data, array_flip(self::FIELDS));
            $next = $fields + $listing->only(self::FIELDS);
            $this->filter->check($next['title'], $next['description'], $next['location']);
            $this->requireUniqueTitle($listing->seller_user_id, $listing->partner_id, $next['category'], $next['title'], $listing->id);

            $listing->update($fields + ['expires_at' => $this->expiry()]);
            if (array_key_exists('media_ids', $data)) {
                $max = $listing->partner_id
                    ? $this->requirePartnerLimit($listing->partner, count($data['media_ids']), false)
                    : RuleSetting::int('listing.max_photos');
                $this->media->attach($user, $listing, $data['media_ids'], $max);
            }
        });
    }

    /** Terjual dan tutup tetap boleh bagi anggota yang dikunci, agar barang tidak tertinggal tayang. */
    public function sold(User $user, Listing $listing): Listing
    {
        $this->requireSeller($user, $listing);

        return $this->locked($user, $listing, function (Listing $listing) {
            $this->requireActive($listing);
            $listing->update(['status' => 'terjual', 'sold_at' => now()]);
        });
    }

    public function close(User $user, Listing $listing): Listing
    {
        $this->requireSeller($user, $listing);

        return $this->locked($user, $listing, function (Listing $listing) {
            $this->requireActive($listing);
            $listing->update(['status' => 'ditutup', 'closed_reason' => 'pemilik', 'closed_at' => now()]);
        });
    }

    public function renew(User $user, Listing $listing): Listing
    {
        $this->requireWriter($user, $listing);

        return $this->locked($user, $listing, function (Listing $listing) {
            $this->requireShown($listing);
            // Hanya yang kedaluwarsa; listing aktif tidak bisa diperpanjang terus-menerus.
            if ($listing->closedReason() !== 'kedaluwarsa') {
                $this->notActive();
            }
            $this->requireUniqueTitle($listing->seller_user_id, $listing->partner_id, $listing->category, $listing->title, $listing->id);
            if ($listing->partner_id) {
                Partner::query()->lockForUpdate()->findOrFail($listing->partner_id);
                $this->requirePartnerLimit($listing->partner, $listing->media()->count(), true);
            }
            $listing->update(['status' => 'aktif', 'closed_reason' => null, 'closed_at' => null, 'expires_at' => $this->expiry()]);
        });
    }

    /** Menutup listing yang lewat masa berlaku. */
    public function expire(?int $sellerId = null): int
    {
        return Listing::query()->where('status', 'aktif')->where('expires_at', '<=', now())
            ->when($sellerId, fn ($q) => $q->where('seller_user_id', $sellerId))
            ->update(['status' => 'ditutup', 'closed_reason' => 'kedaluwarsa', 'closed_at' => now()]);
    }

    private function locked(User $user, Listing $listing, callable $change): Listing
    {
        return DB::transaction(function () use ($user, $listing, $change) {
            $listing = Listing::query()->lockForUpdate()->findOrFail($listing->id);
            abort_unless($listing->seller_user_id === $user->id, 403);
            $change($listing);

            return $listing;
        });
    }

    private function requireSeller(User $user, Listing $listing): void
    {
        if ($listing->partner_id === null) {
            $this->access->member($user);
        }
    }

    /** Listing mitra mengikuti kepemilikan usaha, bukan keanggotaan. */
    private function requireWriter(User $user, Listing $listing): void
    {
        if ($listing->partner_id === null) {
            $this->access->writer($user);
        } elseif ($listing->seller_user_id === $user->id) {
            $this->partners->requireNotRevoked($listing->partner);
        }
    }

    /** @return int batas foto paket */
    private function requirePartnerLimit(Partner $partner, int $photos, bool $adding): int
    {
        $current = $partner->current()
            ?? throw new DomainError('package_feature_unavailable', 'Listing usaha memerlukan langganan mitra aktif.', 403);
        $limit = $current->package->benefits['active_listings'];
        if ($adding && $limit !== null
            && Listing::query()->where('partner_id', $partner->id)->where('status', 'aktif')->where('expires_at', '>', now())->count() >= $limit) {
            throw new DomainError('listing_limit_reached', "Paket Anda paling banyak {$limit} listing aktif.", 409);
        }
        $max = (int) $current->package->benefits['photos_per_listing'];
        if ($photos > $max) {
            throw new DomainError('photo_limit_exceeded', "Paket Anda paling banyak {$max} foto per listing.");
        }

        return $max;
    }

    private function requireActive(Listing $listing): void
    {
        if ($listing->effectiveStatus() !== 'aktif') {
            $this->notActive();
        }
    }

    private function notActive(): never
    {
        throw new DomainError('listing_not_active', 'Listing ini sudah tidak aktif.', 409);
    }

    private function requireShown(Listing $listing): void
    {
        if ($listing->isHidden()) {
            throw new DomainError('content_hidden', 'Listing ini disembunyikan moderator.', 409);
        }
    }

    private function requireUniqueTitle(int $sellerId, ?int $partnerId, string $category, string $title, ?int $except = null): void
    {
        $this->expire($sellerId);

        if (Listing::query()->where('seller_user_id', $sellerId)->where('partner_id', $partnerId)->where('category', $category)->where('status', 'aktif')
            ->whereRaw('lower(title) = lower(?)', [$title])->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw new DomainError('duplicate_listing', 'Anda sudah punya listing aktif dengan judul ini.', 409);
        }
    }

    private function expiry(): CarbonInterface
    {
        return now()->addDays(RuleSetting::int('listing.expiry_days'));
    }
}
