<?php

namespace App\Modules\Partners\Actions;

use App\Models\User;
use App\Modules\Community\ForumAccess;
use App\Modules\Moderation\Blocks;
use App\Modules\Moderation\ContentFilter;
use App\Modules\Partners\Models\Inquiry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\PartnerAccess;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Log kejadian, leads, dan pesan anggota ke mitra. Statistik hanya berasal dari log ini. */
class Engagement
{
    public const SOURCES = ['langsung', 'direktori', 'pencarian', 'banner', 'pin'];

    public function __construct(
        private readonly PartnerAccess $access,
        private readonly ForumAccess $members,
        private readonly ContentFilter $filter,
        private readonly Blocks $blocks,
    ) {}

    /** Kunjungan pemilik sendiri tidak dihitung. */
    public function view(Partner $partner, ?User $user, string $source, ?int $listingId = null): void
    {
        if ($partner->status !== 'lolos' || $this->isBot() || $this->access->isOwner($user, $partner)) {
            return;
        }
        DB::table('partner_events')->insert($this->event($partner, $listingId ? 'lihat_listing' : 'lihat_profil', $source)
            + ['listing_id' => $listingId, 'user_id' => $user?->id]);
    }

    /** Perayap dan skrip tidak dihitung sebagai pengunjung. */
    private function isBot(): bool
    {
        $agent = (string) request()->userAgent();

        return $agent === '' || preg_match('/bot|crawl|spider|slurp|headless|preview|curl|wget|python|httpclient|scrapy/i', $agent) === 1;
    }

    /** Server memutuskan klik sah: anggota, satu per hari per mitra, bukan pengurus atau pihak mitra. */
    public function whatsappClick(User $user, Partner $partner, string $source): string
    {
        abort_unless($partner->status === 'lolos', 404);
        $member = $this->members->member($user);
        $this->blocks->requireInteraction($user->id, $partner->owner_user_id);

        $row = $this->event($partner, 'klik_wa', $source) + ['user_id' => $user->id, 'member_profile_id' => $member->id];
        $eligible = ! $this->access->isConnected($user, $partner) && ! $this->access->isOfficer($user);
        // Indeks unik parsial menolak klik sah kedua di hari yang sama.
        if (! $eligible || DB::table('partner_events')->insertOrIgnore($row + ['valid' => true]) === 0) {
            DB::table('partner_events')->insert($row);
        }

        return 'https://wa.me/'.$partner->whatsapp;
    }

    public function lead(User $user, Partner $partner, string $type): void
    {
        abort_unless($partner->status === 'lolos', 404);
        $member = $this->members->member($user);
        if (! $partner->benefit('leads')) {
            throw new DomainError('package_feature_unavailable', 'Mitra ini tidak menerima permintaan lewat portal.', 403);
        }
        $this->blocks->requireInteraction($user->id, $partner->owner_user_id);
        DB::table('partner_leads')->insert(['partner_id' => $partner->id, 'member_profile_id' => $member->id, 'type' => $type]);
    }

    public function ask(User $user, Partner $partner, string $type, string $body): Inquiry
    {
        abort_unless($partner->status === 'lolos', 404);
        $member = $this->members->member($user);
        if ($this->access->isOwner($user, $partner)) {
            throw new DomainError('self_review', 'Tidak bisa menghubungi usaha sendiri.', 403);
        }
        $this->blocks->requireInteraction($user->id, $partner->owner_user_id);
        $this->filter->check($body);

        return DB::transaction(function () use ($user, $partner, $member, $type, $body) {
            $inquiry = Inquiry::query()->create([
                'partner_id' => $partner->id, 'member_profile_id' => $member->id, 'member_user_id' => $user->id, 'type' => $type,
            ]);
            DB::table('partner_inquiry_messages')->insert(['inquiry_id' => $inquiry->id, 'sender_user_id' => $user->id, 'body' => $body]);

            return $inquiry;
        });
    }

    public function send(User $user, Inquiry $inquiry, string $body): void
    {
        $owner = $this->requireParticipant($user, $inquiry);
        $this->blocks->requireInteraction($user->id, $owner ? $inquiry->member_user_id : $inquiry->partner->owner_user_id);
        $this->filter->check($body);
        DB::transaction(function () use ($user, $inquiry, $body, $owner) {
            DB::table('partner_inquiry_messages')->insert(['inquiry_id' => $inquiry->id, 'sender_user_id' => $user->id, 'body' => $body]);
            if ($owner) {
                Inquiry::query()->whereKey($inquiry->id)->whereNull('first_reply_at')->update(['first_reply_at' => now()]);
            }
        });
    }

    /** @return bool true bila yang membuka adalah pemilik mitra */
    public function requireParticipant(User $user, Inquiry $inquiry): bool
    {
        $owner = $this->access->isOwner($user, $inquiry->partner);
        abort_unless($owner || $inquiry->member_user_id === $user->id, 404);

        return $owner;
    }

    private function event(Partner $partner, string $type, string $source): array
    {
        return [
            'partner_id' => $partner->id, 'type' => $type,
            'source' => in_array($source, self::SOURCES, true) ? $source : 'langsung',
            'occurred_on' => now('Asia/Jakarta')->toDateString(), 'created_at' => now(),
        ];
    }
}
