<?php

namespace Tests\Feature\Partners;

use App\Modules\Finance\Models\Invoice;
use App\Modules\Partners\Models\PartnerSlot;
use Illuminate\Support\Facades\DB;

class SubscriptionTest extends PartnerTestCase
{
    public function test_second_official_partner_in_a_region_waits_and_other_kind_is_free(): void
    {
        $first = $this->active('official');
        $second = $this->apply($this->account_());
        $this->subscribe($second, 'official');
        $this->approve($second)->assertOk()->assertJsonPath('data.pending', null);

        $this->assertSame('antre_slot', $second->subscriptions()->sole()->status);
        $this->assertNull($second->subscriptions()->sole()->invoice_id);
        $this->assertSame('antre', PartnerSlot::query()->where('partner_id', $second->id)->value('status'));
        $this->assertRejectedByDatabase('partner_slots_one_holder', fn () => PartnerSlot::query()->where('partner_id', $second->id)->update(['status' => 'ditahan']));

        // Toko di wilayah yang sama dan bengkel di wilayah lain tidak terhalang.
        $this->active('official', 'toko');
        $this->active('official', 'bengkel', regional: $this->east);
        $this->assertSame(3, PartnerSlot::query()->where('status', 'terisi')->count());
        $this->assertSame('terisi', PartnerSlot::query()->where('partner_id', $first->id)->value('status'));
    }

    public function test_slot_passes_to_the_queue_when_holder_does_not_renew(): void
    {
        $first = $this->active('official');
        $second = $this->apply($this->account_());
        $this->subscribe($second, 'official');
        $this->approve($second);

        $this->travel_('2027-12-23 09:00');
        $this->artisan('partners:evaluate')->assertSuccessful();

        $this->assertSame('dilepas', PartnerSlot::query()->where('partner_id', $first->id)->value('status'));
        $this->assertSame('ditahan', PartnerSlot::query()->where('partner_id', $second->id)->value('status'));
        $this->assertNotNull($this->invoiceIdOf($second));
    }

    public function test_cancelling_before_payment_frees_the_held_slot(): void
    {
        $first = $this->apply($this->account_());
        $this->subscribe($first, 'official');
        $this->approve($first);
        $this->api($first->owner, 'POST', "/me/partners/{$first->id}/cancel")->assertOk();

        $this->assertSame('batal', Invoice::query()->sole()->status->value);
        $this->assertSame(0, PartnerSlot::query()->whereIn('status', ['ditahan', 'terisi', 'antre'])->count());
    }

    public function test_upgrade_charges_prorated_difference_and_keeps_end_date(): void
    {
        $partner = $this->active('pro');
        $ends = $partner->current()->ends_at;
        $this->travel_('2027-06-23 10:00');

        $quote = $this->api($partner->owner, 'GET', "/me/partners/{$partner->id}/upgrade-quote?package_code=premium")->assertOk()->json('data');
        $this->assertSame([182, 365, 74_794], [$quote['remaining_days'], $quote['total_days'], $quote['amount']]);
        $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/upgrade", ['package_code' => 'premium', 'terms_accepted' => true], 'naik')
            ->assertCreated()->assertJsonPath('data.pending.amount_due', 74_794);
        $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/upgrade", ['package_code' => 'premium', 'terms_accepted' => true], 'naik')->assertOk();
        // Paket lama tetap berlaku sampai selisihnya terverifikasi.
        $this->assertSame('pro', $partner->refresh()->current()->package->code);

        $this->settle($partner, $this->invoiceIdOf($partner));
        $current = $partner->refresh()->current();
        $this->assertSame('premium', $current->package->code);
        $this->assertEquals($ends, $current->ends_at);
    }

    public function test_downgrade_only_at_renewal(): void
    {
        $partner = $this->active('premium');

        $this->subscribe($partner, 'pro')->assertConflict()->assertJsonPath('code', 'downgrade_only_at_renewal');
        $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/upgrade", ['package_code' => 'pro', 'terms_accepted' => true])
            ->assertConflict()->assertJsonPath('code', 'downgrade_only_at_renewal');
        $this->subscribe($partner, 'premium')->assertUnprocessable()->assertJsonPath('code', 'renewal_not_open');

        $this->travel_('2027-12-01 10:00');
        $this->assertSame(30, $this->api($partner->owner, 'GET', "/me/partners/{$partner->id}")->json('data.reminder_due'));
        // Verifikasi ulang tiap perpanjangan: berkas lama tidak cukup.
        $this->subscribe($partner, 'pro')->assertUnprocessable()->assertJsonPath('code', 'documents_incomplete');
        $this->documents($partner->owner, $partner->id, 'bengkel');
        $this->subscribe($partner, 'pro')->assertCreated();
        $this->approve($partner)->assertOk();
        $ends = $partner->current()->ends_at;
        $this->settle($partner, $this->invoiceIdOf($partner));

        $this->assertSame('premium', $partner->refresh()->current()->package->code);
        $this->travel_('2027-12-23 10:00');
        $current = $partner->refresh()->current();
        $this->assertSame('pro', $current->package->code);
        $this->assertEquals($ends, $current->starts_at);
    }

    public function test_expiry_turns_badge_and_priority_off_and_keeps_reviews(): void
    {
        $partner = $this->active('premium');
        $plain = $this->active('terverifikasi', 'toko');
        $this->review($partner, $this->memberUser())->assertCreated();
        $this->assertSame($partner->id, $this->api(null, 'GET', '/partners')->json('data.0.id'));

        // Tanpa scheduler pun sudah mati.
        $this->travel_('2027-12-22 10:00:01');
        $this->assertNull($partner->refresh()->current());
        $this->api(null, 'GET', "/partners/{$partner->id}")->assertOk()->assertJsonPath('data.badge', null)->assertJsonPath('data.rating.count', 1);
        $this->assertCount(1, $this->api(null, 'GET', "/partners/{$partner->id}/reviews")->json('data'));
        $this->assertNotNull($plain->id);
    }

    public function test_listing_and_photo_limits_follow_the_package(): void
    {
        $partner = $this->active('terverifikasi', 'toko');
        $path = "/me/partners/{$partner->id}/listings";

        $photos = fn (int $count) => array_map(fn (int $i) => $this->upload($partner->owner, '/media', ['image' => $this->proof($i)])
            ->assertCreated()->json('data.id'), range(1, $count));
        $this->api($partner->owner, 'POST', $path, $this->listingData(['media_ids' => $photos(6)]))
            ->assertUnprocessable()->assertJsonPath('code', 'photo_limit_exceeded');
        $this->api($partner->owner, 'POST', $path, $this->listingData(['media_ids' => $photos(5)]))->assertCreated();

        foreach (range(2, 10) as $i) {
            $this->api($partner->owner, 'POST', $path, $this->listingData())->assertCreated();
        }
        $this->api($partner->owner, 'POST', $path, $this->listingData())->assertConflict()->assertJsonPath('code', 'listing_limit_reached');
        $this->assertSame(10, DB::table('listings')->where('partner_id', $partner->id)->count());
    }

    public function test_listing_needs_an_active_subscription(): void
    {
        $partner = $this->active('terverifikasi', 'toko');
        $this->travel_('2028-01-01 10:00');

        $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/listings", $this->listingData())
            ->assertForbidden()->assertJsonPath('code', 'package_feature_unavailable');
    }

    public function test_overdue_invoice_is_cancelled(): void
    {
        $partner = $this->apply($this->account_());
        $this->subscribe($partner, 'official');
        $this->approve($partner);

        $this->travel_('2027-02-01 10:00');
        $this->artisan('partners:evaluate')->assertSuccessful();

        $this->assertSame('batal', $partner->subscriptions()->sole()->status);
        $this->assertSame(0, PartnerSlot::query()->where('status', 'ditahan')->count());
    }
}
