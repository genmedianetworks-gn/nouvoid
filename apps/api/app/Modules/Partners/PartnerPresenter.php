<?php

namespace App\Modules\Partners;

use App\Models\User;
use App\Modules\Community\ForumAccess;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Community\Models\Listing;
use App\Modules\Community\Presenter;
use App\Modules\Content\MediaStorage;
use App\Modules\Content\Models\Media;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Partners\Actions\Guarantee;
use App\Modules\Partners\Actions\Placements;
use App\Modules\Partners\Actions\ResponseMetrics;
use App\Modules\Partners\Actions\Subscriptions;
use App\Modules\Partners\Models\GuaranteeClaim;
use App\Modules\Partners\Models\Highlight;
use App\Modules\Partners\Models\Inquiry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerDocument;
use App\Modules\Partners\Models\PartnerPackage;
use App\Modules\Partners\Models\PartnerReview;
use App\Modules\Partners\Models\PartnerSubscription;
use App\Modules\Partners\Models\Placement;
use App\Modules\Partners\Models\RatingDowngrade;
use App\Modules\Partners\Models\Voucher;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Bentuk jawaban mitra: publik, pemilik, dan pemeriksa dipisah supaya berkas tidak bocor. */
class PartnerPresenter
{
    public function __construct(
        private readonly MediaStorage $storage,
        private readonly ForumAccess $members,
        private readonly ResponseMetrics $metrics,
        private readonly Placements $placements,
        private readonly Subscriptions $subscriptions,
        private readonly Guarantee $guarantee,
    ) {}

    public function card(Partner $partner): array
    {
        $rating = PartnerReview::query()->where('partner_id', $partner->id)->where('status', 'terbit')
            ->selectRaw('count(*) as total, avg(rating) as average')->toBase()->first();

        return [
            'id' => $partner->id, 'kind' => $partner->kind, 'business_name' => $partner->business_name,
            'regional' => ['id' => $partner->regional_id, 'name' => $partner->regional->name],
            'address' => $partner->address, 'badge' => $partner->badge(), 'fast_response' => $this->metrics->isFast($partner),
            'rating' => ['count' => (int) $rating->total, 'average' => $rating->total ? round((float) $rating->average, 1) : null],
        ];
    }

    public function detail(Partner $partner, ?User $viewer): array
    {
        $member = $viewer !== null && $this->members->findMember($viewer) !== null;
        $insider = $member || ($viewer !== null && $viewer->id === $partner->owner_user_id);
        $current = $partner->current();

        return $this->card($partner) + [
            'maps_url' => $partner->maps_url, 'hours' => $partner->hours, 'services' => $partner->services,
            'highlights' => $current?->package->benefits['highlights'] ?? false ? $this->highlights($partner) : [],
            'showcases' => $current?->package->benefits['showcases'] ?? false ? $this->showcases($partner) : [],
            // Lapak hanya untuk anggota, sama seperti daftar listing.
            'listings' => $insider ? $this->listings($partner) : [],
            'can' => [
                'contact' => $member && $viewer->id !== $partner->owner_user_id,
                'review' => $member && $viewer->id !== $partner->owner_user_id && ! PartnerReview::query()->where('partner_id', $partner->id)
                    ->whereHas('member', fn ($q) => $q->where('user_id', $viewer->id))->exists(),
                'leads' => $member && (bool) ($current?->package->benefits['leads'] ?? false),
            ],
        ];
    }

    public function review(PartnerReview $review, ?User $viewer): array
    {
        return [
            'id' => $review->id, 'rating' => $review->rating, 'body' => $review->body,
            'author' => ['name' => Presenter::publicName($review->member->full_name)],
            'reply' => $review->reply, 'replied_at' => $review->replied_at?->toIso8601String(),
            'created_at' => $review->created_at->toIso8601String(),
            'can_report' => $viewer !== null && $review->member->user_id !== $viewer->id,
        ];
    }

    public function owner(Partner $partner): array
    {
        $current = $partner->current();
        $latest = $partner->subscriptions()->with('package', 'invoice')->orderByDesc('id')->first();
        $pending = $latest !== null && in_array($latest->status, PartnerSubscription::OPEN, true) ? $latest : null;
        $benefits = $current?->package->benefits;
        $month = now('Asia/Jakarta')->format('Y-m');
        $daysLeft = $current ? (int) ceil(now()->diffInDays($current->ends_at)) : null;
        $claim = GuaranteeClaim::query()->where('partner_id', $partner->id)->orderByDesc('id')->first();
        $downgrade = RatingDowngrade::query()->where('partner_id', $partner->id)->whereIn('status', RatingDowngrade::OPEN)->first();

        return $this->card($partner) + [
            'status' => $partner->status, 'whatsapp' => $partner->whatsapp, 'maps_url' => $partner->maps_url,
            'hours' => $partner->hours, 'services' => $partner->services, 'badge_held' => $partner->badge_hold_at !== null,
            'rejection_reason' => $partner->rejection_reason, 'revoke_reason' => $partner->revoke_reason,
            'subscription' => $current ? $this->subscription($current) : null,
            'pending' => $pending ? $this->subscription($pending) : null,
            'days_left' => $daysLeft,
            'reminder_due' => $daysLeft === null ? null : collect([1, 7, 30])->first(fn (int $days) => $daysLeft <= $days),
            'quotas' => $benefits ? [
                'pin_thread' => ['limit' => $benefits['pins_per_month'], 'used' => $this->placements->used($partner, 'pin_thread', $month)],
                'banner_kategori' => ['limit' => $benefits['category_banners_per_month'], 'used' => $this->placements->used($partner, 'banner_kategori', $month)],
            ] : null,
            'features' => collect(['stats_level', 'highlights', 'showcases', 'vouchers', 'leads', 'guarantee', 'home_banner_rotation', 'active_listings', 'photos_per_listing'])
                ->mapWithKeys(fn (string $key) => [$key => $benefits[$key] ?? null])->all(),
            'banner_categories' => ForumCategory::query()->where("relevant_{$partner->kind}", true)->where('status', 'aktif')
                ->orderBy('sort_order')->get(['id', 'name'])->toArray(),
            'documents' => $this->documents($partner),
            'placements' => Placement::query()->where('partner_id', $partner->id)->with('invoice')->orderByDesc('id')->limit(20)->get()
                ->map(fn (Placement $placement) => $this->placement($placement))->all(),
            'vouchers' => Voucher::query()->where('partner_id', $partner->id)->orderByDesc('id')->limit(20)->get()
                ->map(fn (Voucher $voucher) => $this->voucher($voucher) + ['status' => $voucher->status, 'rejection_reason' => $voucher->rejection_reason])->all(),
            'highlights' => $this->highlights($partner), 'showcases' => $this->showcases($partner), 'listings' => $this->listings($partner),
            'leads' => DB::table('partner_leads')->join('member_profiles', 'member_profiles.id', '=', 'partner_leads.member_profile_id')
                ->where('partner_id', $partner->id)->orderByDesc('partner_leads.id')->limit(20)
                ->get(['partner_leads.id', 'partner_leads.type', 'full_name as name', 'partner_leads.created_at'])->all(),
            'inquiries' => Inquiry::query()->where('partner_id', $partner->id)->orderByDesc('id')->limit(20)->get()
                ->map(fn (Inquiry $inquiry) => $this->inquiry($inquiry))->all(),
            'guarantee_claim' => $claim ? $this->claim($claim) : null,
            'rating_downgrade' => $downgrade ? $this->downgrade($downgrade) : null,
            'can' => [
                'subscribe' => $partner->status !== 'dicabut' && $pending === null && $current === null,
                'renew' => $pending === null && $current !== null && $daysLeft <= RuleSetting::int('partners.renewal_window_days'),
                'upgrade' => $pending === null && $current !== null,
                'cancel' => $pending !== null,
                'claim_guarantee' => $this->claimable($partner),
            ],
            'upgrades' => $current && $pending === null ? $this->upgrades($partner, $current) : [],
        ];
    }

    /** Untuk divisi mitra dan ketua regional; berkas hanya untuk divisi mitra. */
    public function application(Partner $partner, bool $withDocuments): array
    {
        $pending = $partner->subscriptions()->where('status', 'pemeriksaan_berkas')->with('package')->first();

        return $this->card($partner) + [
            'status' => $partner->status, 'whatsapp' => $partner->whatsapp, 'maps_url' => $partner->maps_url,
            'services' => $partner->services, 'badge_held' => $partner->badge_hold_at !== null,
            'regional_note' => $partner->regional_note, 'owner_name' => $partner->owner->name,
            'owner_is_member' => $partner->owner->memberProfile !== null,
            'pending' => $pending ? $this->subscription($pending) : null,
            'documents' => $withDocuments ? $this->documents($partner) : [],
            'reports' => $withDocuments ? DB::table('content_reports')->where('target_type', 'partner')->where('target_id', $partner->id)
                ->whereIn('status', ['baru', 'ditinjau'])->get(['id', 'reason', 'note'])->all() : [],
        ];
    }

    public function subscription(PartnerSubscription $subscription): array
    {
        return [
            'id' => $subscription->id, 'type' => $subscription->type, 'status' => $subscription->effectiveStatus(),
            'package' => ['code' => $subscription->package->code, 'name' => $subscription->package->name],
            'price' => $subscription->price_snapshot, 'amount_due' => $subscription->amount_due, 'invoice_id' => $subscription->invoice_id,
            'starts_at' => $subscription->starts_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
            'ends_at' => $subscription->ends_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
        ];
    }

    public function placement(Placement $placement): array
    {
        return [
            'id' => $placement->id, 'type' => $placement->type, 'status' => $placement->status, 'source' => $placement->source,
            'thread_id' => $placement->thread_id, 'forum_category_id' => $placement->forum_category_id, 'invoice_id' => $placement->invoice_id,
            'starts_at' => $placement->starts_at->toIso8601String(), 'ends_at' => $placement->ends_at->toIso8601String(),
            'rejection_reason' => $placement->rejection_reason, 'media' => $this->media(Placement::KIND, $placement->id),
        ];
    }

    public function banner(Placement $placement): array
    {
        return [
            'id' => $placement->id, 'partner' => ['id' => $placement->partner_id, 'name' => $placement->partner->business_name],
            'paid' => true, 'media' => $this->media(Placement::KIND, $placement->id),
        ];
    }

    public function voucher(Voucher $voucher): array
    {
        return [
            'id' => $voucher->id, 'partner' => ['id' => $voucher->partner_id, 'name' => $voucher->partner->business_name],
            'title' => $voucher->title, 'terms' => $voucher->terms, 'valid_from' => $voucher->valid_from->toDateString(),
            'valid_until' => $voucher->valid_until->toDateString(), 'quota' => $voucher->quota, 'claimed' => $voucher->claimed,
        ];
    }

    public function inquiry(Inquiry $inquiry): array
    {
        return [
            'id' => $inquiry->id, 'type' => $inquiry->type, 'partner_id' => $inquiry->partner_id,
            'replied' => $inquiry->first_reply_at !== null, 'created_at' => $inquiry->created_at->toIso8601String(),
            'preview' => DB::table('partner_inquiry_messages')->where('inquiry_id', $inquiry->id)->orderBy('id')->value('body'),
        ];
    }

    public function claim(GuaranteeClaim $claim): array
    {
        return [
            'id' => $claim->id, 'partner_id' => $claim->partner_id, 'status' => $claim->status, 'refund_amount' => $claim->refund_amount,
            'used_value' => $claim->used_value, 'formula' => $claim->formula, 'rejection_reason' => $claim->rejection_reason,
        ];
    }

    public function downgrade(RatingDowngrade $downgrade): array
    {
        return [
            'id' => $downgrade->id, 'partner_id' => $downgrade->partner_id, 'status' => $downgrade->status, 'figures' => $downgrade->figures,
            'appeal_deadline_at' => $downgrade->appeal_deadline_at->toIso8601String(), 'appeal_reason' => $downgrade->appeal_reason,
        ];
    }

    private function claimable(Partner $partner): bool
    {
        if (GuaranteeClaim::query()->where('partner_id', $partner->id)->where('status', '!=', 'ditolak')->exists()) {
            return false;
        }
        try {
            $this->guarantee->figures($partner);

            return true;
        } catch (DomainError) {
            return false;
        }
    }

    private function upgrades(Partner $partner, PartnerSubscription $current): array
    {
        return PartnerPackage::onSale()->filter(fn (PartnerPackage $p) => $p->rank > $current->package->rank && $p->price > $current->price_snapshot)
            ->map(fn (PartnerPackage $p) => ['name' => $p->name] + $this->subscriptions->quote($partner, $p->code))->values()->all();
    }

    private function documents(Partner $partner): array
    {
        return PartnerDocument::query()->where('partner_id', $partner->id)->whereNull('purged_at')->orderBy('id')->get()
            ->map(fn (PartnerDocument $d) => ['id' => $d->id, 'type' => $d->type, 'media' => $this->media(PartnerDocument::KIND, $d->id)])->all();
    }

    private function highlights(Partner $partner): array
    {
        return Highlight::query()->where('partner_id', $partner->id)->orderBy('sort_order')->get()
            ->map(fn (Highlight $h) => ['id' => $h->id, 'title' => $h->title, 'media' => $this->media(Highlight::KIND, $h->id)])->all();
    }

    private function showcases(Partner $partner): array
    {
        return DB::table('partner_showcases')->where('partner_id', $partner->id)->orderBy('id')->get()
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name,
                'listing_ids' => DB::table('partner_showcase_listings')->where('showcase_id', $s->id)->pluck('listing_id')->all()])->all();
    }

    private function listings(Partner $partner): array
    {
        return Listing::query()->where('partner_id', $partner->id)->onSale()->with('media')->orderByDesc('id')->limit(60)->get()
            ->map(fn (Listing $l) => ['id' => $l->id, 'title' => $l->title, 'price' => $l->price,
                'cover' => $l->media->first() ? $this->storage->shape($l->media->first())['variants']['thumb']['url'] : null])->all();
    }

    private function media(string $type, int $id): array
    {
        return Media::query()->where('owner_type', $type)->where('owner_id', $id)->orderBy('sort_order')->get()
            ->map(fn (Media $media) => $this->storage->shape($media))->all();
    }
}
