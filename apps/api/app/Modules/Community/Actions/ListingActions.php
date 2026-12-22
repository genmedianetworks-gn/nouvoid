<?php

namespace App\Modules\Community\Actions;

use App\Models\User;
use App\Modules\Community\ForumAccess;
use App\Modules\Community\Models\Listing;
use App\Modules\Content\MediaStorage;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Moderation\ContentFilter;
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
    ) {}

    public function create(User $user, array $data, string $key): Listing
    {
        $member = $this->access->writer($user);

        return DB::transaction(function () use ($user, $member, $data, $key) {
            MemberProfile::query()->lockForUpdate()->findOrFail($member->id);

            $previous = Listing::query()->where('seller_member_id', $member->id)->where('idempotency_key', $key)->first();
            if ($previous !== null) {
                return $previous->title === $data['title'] && $previous->price === (int) $data['price']
                    ? $previous
                    : throw new DomainError('idempotency_conflict', 'Idempotency-Key sudah dipakai untuk kiriman lain.', 409);
            }

            $this->filter->check($data['title'], $data['description'], $data['location']);
            $this->requireUniqueTitle($member->id, $data['category'], $data['title']);

            $listing = Listing::query()->create(array_intersect_key($data, array_flip(self::FIELDS)) + [
                'seller_member_id' => $member->id, 'organization_id' => $this->access->chapterOf($member),
                'expires_at' => $this->expiry(), 'idempotency_key' => $key,
            ]);
            $this->media->attach($user, $listing, $data['media_ids'] ?? [], RuleSetting::int('listing.max_photos'));

            return $listing;
        });
    }

    public function update(User $user, Listing $listing, array $data): Listing
    {
        $this->access->writer($user);

        return $this->locked($user, $listing, function (Listing $listing) use ($user, $data) {
            $this->requireActive($listing);
            $this->requireShown($listing);
            $fields = array_intersect_key($data, array_flip(self::FIELDS));
            $next = $fields + $listing->only(self::FIELDS);
            $this->filter->check($next['title'], $next['description'], $next['location']);
            $this->requireUniqueTitle($listing->seller_member_id, $next['category'], $next['title'], $listing->id);

            $listing->update($fields + ['expires_at' => $this->expiry()]);
            if (array_key_exists('media_ids', $data)) {
                $this->media->attach($user, $listing, $data['media_ids'], RuleSetting::int('listing.max_photos'));
            }
        });
    }

    /** Terjual dan tutup tetap boleh bagi anggota yang dikunci, agar barang tidak tertinggal tayang. */
    public function sold(User $user, Listing $listing): Listing
    {
        $this->access->member($user);

        return $this->locked($user, $listing, function (Listing $listing) {
            $this->requireActive($listing);
            $listing->update(['status' => 'terjual', 'sold_at' => now()]);
        });
    }

    public function close(User $user, Listing $listing): Listing
    {
        $this->access->member($user);

        return $this->locked($user, $listing, function (Listing $listing) {
            $this->requireActive($listing);
            $listing->update(['status' => 'ditutup', 'closed_reason' => 'pemilik', 'closed_at' => now()]);
        });
    }

    public function renew(User $user, Listing $listing): Listing
    {
        $this->access->writer($user);

        return $this->locked($user, $listing, function (Listing $listing) {
            $this->requireShown($listing);
            // Hanya yang kedaluwarsa; listing aktif tidak bisa diperpanjang terus-menerus.
            if ($listing->closedReason() !== 'kedaluwarsa') {
                $this->notActive();
            }
            $this->requireUniqueTitle($listing->seller_member_id, $listing->category, $listing->title, $listing->id);
            $listing->update(['status' => 'aktif', 'closed_reason' => null, 'closed_at' => null, 'expires_at' => $this->expiry()]);
        });
    }

    /** Menutup listing yang lewat masa berlaku. */
    public function expire(?int $sellerId = null): int
    {
        return Listing::query()->where('status', 'aktif')->where('expires_at', '<=', now())
            ->when($sellerId, fn ($q) => $q->where('seller_member_id', $sellerId))
            ->update(['status' => 'ditutup', 'closed_reason' => 'kedaluwarsa', 'closed_at' => now()]);
    }

    private function locked(User $user, Listing $listing, callable $change): Listing
    {
        return DB::transaction(function () use ($user, $listing, $change) {
            $listing = Listing::query()->lockForUpdate()->findOrFail($listing->id);
            abort_unless($listing->author->user_id === $user->id, 403);
            $change($listing);

            return $listing;
        });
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

    private function requireUniqueTitle(int $sellerId, string $category, string $title, ?int $except = null): void
    {
        $this->expire($sellerId);

        if (Listing::query()->where('seller_member_id', $sellerId)->where('category', $category)->where('status', 'aktif')
            ->whereRaw('lower(title) = lower(?)', [$title])->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw new DomainError('duplicate_listing', 'Anda sudah punya listing aktif dengan judul ini.', 409);
        }
    }

    private function expiry(): CarbonInterface
    {
        return now()->addDays(RuleSetting::int('listing.expiry_days'));
    }
}
