<?php

namespace Tests\Feature\Partners;

use App\Modules\Partners\Models\Inquiry;
use Illuminate\Support\Facades\DB;

class EngagementTest extends PartnerTestCase
{
    public function test_voucher_needs_terms_period_quota_and_approval(): void
    {
        $partner = $this->active('premium');
        $path = "/me/partners/{$partner->id}/vouchers";
        $data = ['title' => 'Potongan servis', 'terms' => 'Sekali pakai.', 'valid_from' => '2026-12-22', 'valid_until' => '2027-01-31', 'quota' => 1];

        foreach (['terms', 'valid_until', 'quota'] as $missing) {
            $this->api($partner->owner, 'POST', $path, array_diff_key($data, [$missing => 1]))->assertUnprocessable();
        }
        $id = $this->api($partner->owner, 'POST', $path, $data)->assertCreated()->json('data.id');
        $member = $this->memberUser();
        $this->api($member, 'POST', "/vouchers/{$id}/claim")->assertNotFound();
        $this->api($this->staff(), 'POST', "/partner-vouchers/{$id}/approve")->assertOk();

        $code = $this->api($member, 'POST', "/vouchers/{$id}/claim")->assertOk()->json('data.code');
        $this->assertSame($code, $this->api($member, 'POST', "/vouchers/{$id}/claim")->json('data.code'));
        $this->api($this->memberUser(), 'POST', "/vouchers/{$id}/claim")->assertConflict()->assertJsonPath('code', 'voucher_sold_out');
        $this->api($this->account_(), 'GET', '/vouchers')->assertOk();

        $pro = $this->active('pro', 'toko');
        $this->api($pro->owner, 'POST', "/me/partners/{$pro->id}/vouchers", $data)->assertForbidden();
    }

    public function test_one_review_per_member_per_partner(): void
    {
        $partner = $this->active('pro');
        $member = $this->memberUser();

        $id = $this->review($partner, $member, 4)->assertCreated()->json('data.id');
        $this->review($partner, $member, 1)->assertConflict()->assertJsonPath('code', 'review_exists');
        $this->review($partner, $this->account_())->assertForbidden()->assertJsonPath('code', 'membership_required');

        $this->api($partner->owner, 'POST', "/partner-reviews/{$id}/reply", ['reply' => 'Terima kasih.'])->assertOk();
        $this->api($member, 'POST', "/partner-reviews/{$id}/reply", ['reply' => 'x'])->assertNotFound();
        $this->assertSame('Terima kasih.', $this->api(null, 'GET', "/partners/{$partner->id}/reviews")->json('data.0.reply'));
    }

    public function test_stats_come_from_events_and_only_one_valid_click_per_day(): void
    {
        $partner = $this->active('premium');
        $member = $this->memberUser();
        $click = fn ($user) => $this->api($user, 'POST', "/partners/{$partner->id}/whatsapp-click", ['source' => 'direktori']);

        $this->assertSame('https://wa.me/6281200000000', $click($member)->assertOk()->json('data.url'));
        $click($member)->assertOk();
        $click($this->officer($this->chapterA, 'ketua_chapter'))->assertOk();
        $click($this->account_())->assertForbidden();
        $this->api($member, 'GET', "/partners/{$partner->id}?source=direktori")->assertOk();
        $this->api($partner->owner, 'GET', "/partners/{$partner->id}")->assertOk();

        $this->assertSame(1, DB::table('partner_events')->where('valid', true)->count());
        $data = $this->api($partner->owner, 'GET', "/me/partners/{$partner->id}/stats")->assertOk()->json('data');
        $this->assertSame([1, 1], [(int) $data['totals']['profile_views'], (int) $data['totals']['whatsapp_clicks']]);
        $this->assertSame('direktori', $data['sources'][0]['source']);
        $this->assertRejectedByDatabase('hanya bertambah', fn () => DB::table('partner_events')->update(['valid' => true]));

        $basic = $this->active('terverifikasi', 'toko');
        $this->api($basic->owner, 'GET', "/me/partners/{$basic->id}/stats")->assertForbidden();
        $this->api($member, 'GET', "/me/partners/{$partner->id}/stats")->assertNotFound();
    }

    public function test_leads_only_for_packages_that_include_them(): void
    {
        $official = $this->active('official');
        $pro = $this->active('pro', 'toko');
        $member = $this->memberUser();

        $this->api($member, 'POST', "/partners/{$official->id}/leads", ['type' => 'servis'])->assertCreated();
        $this->api($member, 'POST', "/partners/{$pro->id}/leads", ['type' => 'servis'])->assertForbidden();
        $this->assertCount(1, $this->api($official->owner, 'GET', "/me/partners/{$official->id}")->json('data.leads'));
    }

    public function test_fast_response_is_computed_from_messages_and_working_hours(): void
    {
        $partner = $this->active('pro');
        // Sabtu 16.30: setengah jam kerja tersisa, Minggu libur, Senin 09.15 baru 45 menit kerja.
        $this->travel_('2026-12-26 16:30');
        $ids = [];
        foreach (range(1, 5) as $i) {
            $member = $this->memberUser();
            $ids[] = [$member, $this->api($member, 'POST', "/partners/{$partner->id}/inquiries", ['type' => 'chat', 'body' => 'Buka?'])->assertCreated()->json('data.id')];
        }
        $complainer = $this->memberUser();
        $complaint = $this->api($complainer, 'POST', "/partners/{$partner->id}/inquiries", ['type' => 'komplain', 'body' => 'Belum selesai.'])->json('data.id');

        $this->travel_('2026-12-28 09:15');
        foreach ($ids as [, $id]) {
            $this->api($partner->owner, 'POST', "/inquiries/{$id}/messages", ['body' => 'Buka.'])->assertOk();
        }
        $this->api($partner->owner, 'POST', "/inquiries/{$complaint}/messages", ['body' => 'Maaf, kami cek.'])->assertOk();
        $this->api($this->memberUser(), 'GET', "/inquiries/{$complaint}/messages")->assertNotFound();
        $this->artisan('partners:response-metrics')->assertSuccessful();

        $metric = DB::table('partner_response_metrics')->where('partner_id', $partner->id)->first();
        $this->assertSame([5, 100, 1, 1, true], [$metric->chats, $metric->percent_on_target, $metric->complaints, $metric->complaints_on_time, $metric->fast_response]);
        $this->api(null, 'GET', "/partners/{$partner->id}")->assertJsonPath('data.fast_response', true);
        $this->assertSame(6, Inquiry::query()->whereNotNull('first_reply_at')->count());
    }

    public function test_highlights_and_showcases_follow_the_package(): void
    {
        $partner = $this->active('premium', 'toko');
        $listing = $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/listings", $this->listingData())->assertCreated()->json('data.id');

        $this->upload($partner->owner, "/me/partners/{$partner->id}/highlights", ['title' => 'promo', 'images' => [$this->proof(5)]])->assertCreated();
        $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/showcases", ['name' => 'Andalan', 'listing_ids' => [$listing]])->assertCreated();
        $detail = $this->api(null, 'GET', "/partners/{$partner->id}")->json('data');
        $this->assertSame(['promo', 'Andalan', []], [$detail['highlights'][0]['title'], $detail['showcases'][0]['name'], $detail['listings']]);

        $basic = $this->active('terverifikasi', 'bengkel');
        $this->upload($basic->owner, "/me/partners/{$basic->id}/highlights", ['title' => 'promo', 'images' => [$this->proof(6)]])->assertForbidden();
    }
}
