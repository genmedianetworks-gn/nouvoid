<?php

namespace Tests\Feature\Partners;

use App\Modules\Partners\Models\Placement;

class PlacementTest extends PartnerTestCase
{
    public function test_pin_quota_is_monthly_and_does_not_carry_over(): void
    {
        $owner = $this->memberUser();
        $partner = $this->active('pro', owner: $owner);
        $category = $this->category();
        $pin = fn () => $this->api($owner, 'POST', "/me/partners/{$partner->id}/pins", ['thread_id' => $this->thread($owner, $category)]);

        // Bulan Desember dibiarkan tidak terpakai.
        $this->travel_('2027-01-05 10:00');
        $pin()->assertCreated();
        $pin()->assertCreated();
        $pin()->assertConflict()->assertJsonPath('code', 'quota_exhausted');

        $listed = $this->api($owner, 'GET', "/forum/categories/{$category->id}/threads")->assertOk()->json('data');
        $this->assertTrue($listed[0]['pinned'] && $listed[0]['paid']);
        $this->assertFalse($listed[2]['pinned']);

        $this->travel_('2027-02-01 00:30');
        $pin()->assertCreated();
        $pin()->assertCreated();
        $pin()->assertConflict();
    }

    public function test_pin_needs_a_relevant_category_and_own_thread(): void
    {
        $owner = $this->memberUser();
        $partner = $this->active('pro', owner: $owner);
        $path = "/me/partners/{$partner->id}/pins";

        $this->api($owner, 'POST', $path, ['thread_id' => $this->thread($owner, $this->category(bengkel: false, toko: true))])
            ->assertUnprocessable()->assertJsonPath('code', 'category_not_relevant');
        $this->api($owner, 'POST', $path, ['thread_id' => $this->thread($this->memberUser(), $this->category())])
            ->assertUnprocessable()->assertJsonPath('code', 'thread_not_pinnable');
    }

    public function test_banner_is_not_shown_without_admin_approval(): void
    {
        $partner = $this->active('premium');
        $category = $this->category();
        $send = fn (string $starts) => $this->upload($partner->owner, "/me/partners/{$partner->id}/banners", [
            'type' => 'banner_kategori', 'forum_category_id' => $category->id, 'starts_at' => $starts, 'image' => $this->proof(3),
        ]);
        $shown = fn () => $this->api(null, 'GET', "/placements/banners?target={$category->id}")->assertOk()->json('data');

        $send('2026-12-23 10:00')->assertUnprocessable()->assertJsonPath('code', 'banner_too_soon');
        $id = $send('2026-12-26 10:00')->assertCreated()->json('data.id');
        $this->travel_('2026-12-26 11:00');
        $this->assertSame([], $shown());

        $this->travel_('2026-12-25 11:00');
        $this->api($this->staff(), 'POST', "/partner-placements/{$id}/approve")->assertUnprocessable()->assertJsonPath('code', 'banner_too_soon');
        $this->travel_('2026-12-23 10:00');
        $this->api($partner->owner, 'POST', "/partner-placements/{$id}/approve")->assertForbidden();
        $this->api($this->staff(), 'POST', "/partner-placements/{$id}/approve")->assertOk();
        $this->assertSame([], $shown());
        $this->travel_('2026-12-26 11:00');
        $this->assertCount(1, $shown());
        $this->assertTrue($shown()[0]['paid']);
        $this->travel_('2027-01-02 11:00');
        $this->assertSame([], $shown());
    }

    public function test_bought_placement_goes_through_an_invoice_and_shows_after_verification(): void
    {
        $owner = $this->memberUser();
        $partner = $this->active('terverifikasi', owner: $owner);
        $category = $this->category();
        $thread = $this->thread($owner, $category);
        $this->api($owner, 'POST', "/me/partners/{$partner->id}/pins", ['thread_id' => $thread])
            ->assertForbidden()->assertJsonPath('code', 'package_feature_unavailable');

        $buy = fn () => $this->api($owner, 'POST', "/me/partners/{$partner->id}/placement-purchases", ['type' => 'pin_thread', 'thread_id' => $thread], 'beli');
        $invoice = $buy()->assertCreated()->json('data.invoice_id');
        $buy()->assertOk()->assertJsonPath('data.invoice_id', $invoice);
        $pinned = fn () => $this->api($owner, 'GET', "/forum/categories/{$category->id}/threads")->json('data.0.pinned');
        $this->assertFalse($pinned());

        $this->settle($partner, $invoice);
        $this->assertTrue($pinned());
        $this->travel_('2026-12-26 10:00');
        $this->assertFalse($pinned());
    }

    public function test_two_content_violations_forfeit_the_month(): void
    {
        $owner = $this->memberUser();
        $partner = $this->active('premium', owner: $owner);
        $category = $this->category();
        $waiting = $this->upload($owner, "/me/partners/{$partner->id}/banners", [
            'type' => 'banner_kategori', 'forum_category_id' => $category->id, 'starts_at' => '2026-12-28 10:00', 'image' => $this->proof(4),
        ])->assertCreated()->json('data.id');
        $moderator = $this->officer($this->national, 'moderator_pusat');
        foreach ([1, 2] as $i) {
            $thread = $this->thread($owner, $category);
            $report = $this->api($this->memberUser(), 'POST', '/reports', ['target_type' => 'thread', 'target_id' => $thread, 'reason' => 'spam'])
                ->assertCreated()->json('data.id');
            $this->api($moderator, 'POST', "/moderation/reports/{$report}/resolve", ['action' => 'sembunyikan', 'violation_category' => 'lainnya'])->assertOk();
        }

        $this->assertSame('dibatalkan', Placement::query()->findOrFail($waiting)->status);
        $this->api($owner, 'POST', "/me/partners/{$partner->id}/pins", ['thread_id' => $this->thread($owner, $category)])
            ->assertConflict()->assertJsonPath('code', 'quota_forfeited');
    }
}
