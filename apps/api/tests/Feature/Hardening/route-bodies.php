<?php

use App\Modules\Community\Models\Listing;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

// Isian yang lolos validasi, supaya yang diuji benar-benar pemeriksaan izinnya.

return [
    'POST api/v1/organizations/{organization}/elections' => [
        'registration_opens_at' => now()->addDay()->format('Y-m-d H:i'), 'registration_closes_at' => now()->addDays(2)->format('Y-m-d H:i'),
        'voting_starts_at' => now()->addDays(3)->format('Y-m-d H:i'), 'voting_ends_at' => now()->addDays(4)->format('Y-m-d H:i'),
        'target_term' => ['name' => 'uji', 'starts_on' => now()->addMonth()->toDateString(), 'ends_on' => now()->addYear()->toDateString()],
    ],
    'POST api/v1/candidates/{candidate}/consent' => ['decision' => 'bersedia'],
    'POST api/v1/candidates/{candidate}/screen' => ['decision' => 'lolos'],
    'POST api/v1/decisions/{decision}/appeals' => ['reason' => 'uji'],
    'POST api/v1/elections/{election}/candidates' => ['member_number' => 'DEMO-0001', 'position_id' => 1, 'vision' => 'v', 'mission' => 'm'],
    'POST api/v1/elections/{election}/committee' => ['members' => [['member_number' => 'DEMO-0001', 'role' => 'ketua'], ['member_number' => 'DEMO-0002', 'role' => 'anggota']], 'sk_document_id' => 1],
    'POST api/v1/elections/{election}/consensus' => ['position_id' => 1, 'note' => 'uji', 'candidate_id' => 1],
    'POST api/v1/elections/{election}/follow-up' => ['position_id' => 1, 'registration_closes_at' => now()->addDays(2)->format('Y-m-d H:i'), 'voting_starts_at' => now()->addDays(3)->format('Y-m-d H:i'), 'voting_ends_at' => now()->addDays(4)->format('Y-m-d H:i')],
    'POST api/v1/elections/{election}/handovers' => ['type' => 'ke_panitia', 'handed_on' => '2026-01-01', 'minutes' => 'uji'],
    'POST api/v1/elections/{election}/votes' => ['position_id' => 1, 'candidate_id' => 1],
    'POST api/v1/events/{event}/committee' => ['member_number' => 'DEMO-0001', 'role' => 'seksi'],
    'POST api/v1/me/partners/{partner}/banners' => ['type' => 'banner_home', 'starts_at' => now()->toDateString(), 'image' => UploadedFile::fake()->image('a.jpg', 1200, 600)],
    'POST api/v1/me/partners/{partner}/documents' => ['type' => 'stok', 'image' => UploadedFile::fake()->image('a.jpg', 1200, 600)],
    'POST api/v1/me/partners/{partner}/highlights' => ['title' => 'promo', 'images' => [UploadedFile::fake()->image('a.jpg', 1200, 600)]],
    'POST api/v1/me/partners/{partner}/listings' => ['category' => Listing::CATEGORIES[0], 'title' => 'uji', 'description' => 'uji', 'price' => 1000, 'condition' => Listing::CONDITIONS[0], 'location' => 'uji'],
    'POST api/v1/me/partners/{partner}/pins' => ['thread_id' => 1],
    'POST api/v1/me/partners/{partner}/placement-purchases' => ['type' => 'pin_thread', 'thread_id' => 1],
    'POST api/v1/me/partners/{partner}/rating-appeals' => ['reason' => 'uji'],
    'POST api/v1/me/partners/{partner}/renew' => ['package_code' => 'uji', 'terms_accepted' => true],
    'POST api/v1/me/partners/{partner}/showcases' => ['name' => 'uji', 'listing_ids' => [1]],
    'POST api/v1/me/partners/{partner}/subscriptions' => ['package_code' => 'uji', 'terms_accepted' => true],
    'POST api/v1/me/partners/{partner}/upgrade' => ['package_code' => 'uji', 'terms_accepted' => true],
    'POST api/v1/me/partners/{partner}/vouchers' => ['title' => 'uji', 'terms' => 'uji', 'valid_from' => now()->toDateString(), 'valid_until' => now()->addMonth()->toDateString(), 'quota' => 1],
    'POST api/v1/organizations/{organization}/org-reports' => ['kind' => 'kegiatan', 'period_start' => '2026-01-01', 'period_end' => '2026-01-31'],
    'POST api/v1/partner-reviews/{partnerReview}/reply' => ['reply' => 'uji'],
    'POST api/v1/partners/{partner}/benefit-usage' => ['type' => 'liputan', 'reference' => 'uji', 'used_on' => '2026-01-01'],
    'POST api/v1/partners/{partner}/connected-members' => ['member_id' => (int) DB::table('member_profiles')->min('id')],
    'POST api/v1/partners/{partner}/regional-input' => ['note' => 'uji'],
    'POST api/v1/partners/{partner}/reject' => ['reason' => 'uji'],
    'POST api/v1/partners/{partner}/revoke' => ['reason' => 'uji'],
];
