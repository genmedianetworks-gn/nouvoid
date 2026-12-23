<?php

namespace Tests\Feature\Partners;

use App\Modules\Finance\Ledger;
use App\Modules\Partners\Actions\Ratings;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerReview;
use Illuminate\Support\Facades\DB;

class TrustTest extends PartnerTestCase
{
    private function reviews(Partner $partner, int $count, string $at, array $account = []): void
    {
        foreach (range(1, $count) as $i) {
            $member = $this->member();
            DB::table('users')->where('id', $member->user_id)->update($account + ['created_at' => '2025-01-01']);
            DB::table('partner_reviews')->insert([
                'partner_id' => $partner->id, 'member_profile_id' => $member->id, 'rating' => 3, 'body' => 'Kurang.',
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
    }

    public function test_rating_downgrade_needs_twenty_eligible_reviews(): void
    {
        $partner = $this->active('premium');
        $this->reviews($partner, 19, '2026-09-10');
        // Akun baru, sedang dilaporkan, dan pihak terhubung tidak dihitung.
        $this->reviews($partner, 2, '2026-09-11', ['created_at' => '2026-09-01']);
        $this->reviews($partner, 2, '2026-09-12');
        [$reported, $connected] = PartnerReview::query()->orderByDesc('id')->limit(2)->get()->all();
        $this->api($this->memberUser(), 'POST', '/reports', ['target_type' => 'ulasan', 'target_id' => $reported->id, 'reason' => 'spam'])->assertCreated();
        $this->api($this->staff(), 'POST', "/partners/{$partner->id}/connected-members", ['member_id' => $connected->member_profile_id])->assertCreated();

        $this->travel_('2027-02-05 10:00');
        $this->assertNull(app(Ratings::class)->figures($partner));
        $this->artisan('partners:evaluate-ratings')->assertSuccessful();
        $this->assertSame(0, DB::table('partner_rating_downgrades')->count());

        $this->reviews($partner, 1, '2026-09-13');
        $this->artisan('partners:evaluate-ratings')->assertSuccessful();
        $this->assertSame('diusulkan', DB::table('partner_rating_downgrades')->value('status'));
        // Masa yang sudah dibayar tidak dipotong.
        $this->assertSame('premium', $partner->refresh()->current()->package->code);
    }

    public function test_appeal_suspends_and_upheld_downgrade_limits_the_next_period(): void
    {
        $partner = $this->active('premium');
        $this->reviews($partner, 20, '2026-09-10');
        $this->travel_('2027-02-05 10:00');
        $this->artisan('partners:evaluate-ratings');
        $id = DB::table('partner_rating_downgrades')->value('id');

        $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/rating-appeals", ['reason' => 'Ulasan tidak wajar.'])->assertOk();
        $this->travel_('2027-03-05 10:00');
        $this->artisan('partners:evaluate-ratings');
        $this->assertSame('banding', DB::table('partner_rating_downgrades')->value('status'));
        $this->api($this->officer($this->national, 'ketua_pusat'), 'POST', "/rating-downgrades/{$id}/decide", ['uphold' => true])->assertForbidden();
        $this->api($this->staff(), 'POST', "/rating-downgrades/{$id}/decide", ['uphold' => true])->assertOk();

        $this->travel_('2027-12-01 10:00');
        $this->documents($partner->owner, $partner->id, 'bengkel');
        $this->subscribe($partner, 'premium')->assertConflict()->assertJsonPath('code', 'package_limited_by_rating');
        $this->subscribe($partner, 'pro')->assertCreated();
    }

    public function test_guarantee_refunds_through_a_reversing_entry(): void
    {
        $partner = $this->active('pro');
        $path = "/me/partners/{$partner->id}/guarantee-claims";
        $this->api($partner->owner, 'POST', $path)->assertConflict()->assertJsonPath('code', 'guarantee_not_eligible');

        $this->travel_('2027-01-25 10:00');
        $claim = $this->api($partner->owner, 'POST', $path)->assertCreated()->json('data');
        // (199000 - 99000) x 331 / 365, belum ada benefit terpakai.
        $this->assertSame(90_684, $claim['refund_amount']);
        $this->api($this->treasurer(), 'POST', "/guarantee-claims/{$claim['id']}/record-refund", ['bank_reference' => 'R1', 'transferred_on' => '2027-01-25'])
            ->assertConflict()->assertJsonPath('code', 'not_approved');
        $this->api($this->staff(), 'POST', "/guarantee-claims/{$claim['id']}/decide", ['approve' => true])->assertOk();
        $this->api($this->staff(), 'POST', "/guarantee-claims/{$claim['id']}/record-refund", ['bank_reference' => 'R1', 'transferred_on' => '2027-01-25'])->assertForbidden();
        $this->api($this->treasurer(), 'POST', "/guarantee-claims/{$claim['id']}/record-refund", ['bank_reference' => 'R1', 'transferred_on' => '2027-01-25'])->assertOk();

        $reversal = DB::table('ledger_entries')->where('kind', 'pembalik')->sole();
        $this->assertSame([90_684, 'keluar', $claim['id']], [$reversal->amount, $reversal->direction, $reversal->guarantee_claim_id]);
        $summary = app(Ledger::class)->summary([$this->national->id]);
        $this->assertSame(199_000 - 90_684, $summary['income']);
        $current = $partner->refresh()->current();
        $this->assertSame('terverifikasi', $current->package->code);
        $this->assertSame('2027-12-22', $current->ends_at->setTimezone('Asia/Jakarta')->toDateString());
        $this->api($partner->owner, 'POST', $path)->assertConflict();
    }

    public function test_payment_entry_without_a_claim_still_cannot_be_reversed(): void
    {
        $this->active('pro');
        $entry = (array) DB::table('ledger_entries')->where('kind', 'pembayaran')->sole();

        $this->assertRejectedByDatabase('tidak bisa dibalik', fn () => DB::table('ledger_entries')->insert([
            'financial_account_id' => $entry['financial_account_id'], 'organization_id' => $entry['organization_id'], 'entry_date' => '2026-12-22',
            'direction' => 'keluar', 'amount' => 1000, 'kind' => 'pembalik', 'category' => $entry['category'],
            'description' => 'x', 'reverses_entry_id' => $entry['id'], 'reason' => 'x',
        ]));
    }

    public function test_guarantee_is_refused_after_a_valid_click(): void
    {
        $partner = $this->active('pro');
        $this->api($this->memberUser(), 'POST', "/partners/{$partner->id}/whatsapp-click")->assertOk();
        $this->travel_('2027-01-25 10:00');

        $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/guarantee-claims")->assertConflict()->assertJsonPath('code', 'guarantee_not_eligible');
    }

    public function test_guarantee_window_and_toko_needs_an_active_listing(): void
    {
        $toko = $this->active('pro', 'toko');
        $path = "/me/partners/{$toko->id}/guarantee-claims";
        $this->travel_('2027-01-20 23:00');
        $this->api($toko->owner, 'POST', $path)->assertConflict();
        $this->travel_('2027-01-21 10:00');
        $this->api($toko->owner, 'POST', $path)->assertConflict();
        $this->api($toko->owner, 'POST', "/me/partners/{$toko->id}/listings", $this->listingData())->assertCreated();
        $this->travel_('2027-02-21 10:00');
        $this->api($toko->owner, 'POST', $path)->assertConflict();
        $this->travel_('2027-02-19 10:00');
        $this->api($toko->owner, 'POST', $path)->assertCreated();
    }

    public function test_only_the_central_partner_division_revokes_and_reviews_survive(): void
    {
        $partner = $this->active('official');
        $this->review($partner, $this->memberUser())->assertCreated();
        $path = "/partners/{$partner->id}/revoke";

        foreach ([$this->officer($this->national, 'ketua_pusat'), $this->officer($this->west, 'ketua_regional'), $partner->owner] as $user) {
            $this->api($user, 'POST', $path, ['reason' => 'x'])->assertForbidden();
        }
        $this->api($this->memberUser(), 'POST', '/reports', ['target_type' => 'partner', 'target_id' => $partner->id, 'reason' => 'penipuan'])->assertCreated();
        $this->api($this->staff(), 'POST', $path, ['reason' => 'Review palsu.'])->assertOk()->assertJsonPath('data.status', 'dicabut');

        $this->assertNull($partner->refresh()->current());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'partner.revoked')->count());
        $this->assertSame(1, PartnerReview::query()->where('status', 'terbit')->count());
        $this->assertSame(0, DB::table('partner_slots')->where('status', 'terisi')->count());
        $this->assertSame(0, DB::table('ledger_entries')->where('kind', 'pembalik')->count());
        $this->api(null, 'GET', "/partners/{$partner->id}")->assertNotFound();
        $this->subscribe($partner, 'pro')->assertConflict()->assertJsonPath('code', 'partner_revoked');
    }

    public function test_listings_and_identity_card_are_kept_for_ninety_days(): void
    {
        $partner = $this->active('terverifikasi', 'toko');
        $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/listings", $this->listingData())->assertCreated();
        $archive = fn () => $this->api($this->staff(), 'POST', "/partners/{$partner->id}/archive-listings");

        $this->travel_('2028-03-01 10:00');
        $archive()->assertConflict()->assertJsonPath('code', 'archive_too_early');
        $this->artisan('partners:evaluate');
        $this->assertSame(0, DB::table('partner_documents')->whereNotNull('purged_at')->count());

        $this->travel_('2028-03-22 10:00');
        $archive()->assertOk();
        $this->artisan('partners:evaluate');
        $this->assertSame(1, DB::table('partner_documents')->where('type', 'ktp')->whereNotNull('purged_at')->count());
        $this->assertSame(1, DB::table('partner_documents')->whereNotNull('purged_at')->count());
    }

    public function test_a_granted_appeal_restores_the_partner_and_the_paid_package_but_the_division_cannot_review_it(): void
    {
        $partner = $this->active('pro');
        $this->api($this->staff(), 'POST', "/partners/{$partner->id}/revoke", ['reason' => 'Laporan pelanggaran'])->assertOk();
        $decision = DB::table('decisions')->where('type', 'pencabutan_mitra')->sole();

        $appeal = $this->api($partner->owner, 'POST', "/decisions/{$decision->id}/appeals", ['reason' => 'Keliru'])->assertCreated()->json('data.id');
        $payload = ['result' => 'dikabulkan', 'note' => 'Bukti baru'];
        $this->api($this->staff(), 'POST', "/appeals/{$appeal}/decide", $payload)->assertStatus(404);
        $this->api($this->officer($this->national, 'ketua_pusat'), 'POST', "/appeals/{$appeal}/decide", $payload)->assertOk();

        $partner->refresh();
        $this->assertSame('lolos', $partner->status);
        $this->assertNull($partner->revoked_at);
        $this->assertSame('aktif', $partner->subscriptions()->sole()->status);
    }
}
