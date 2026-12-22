<?php

namespace Tests\Feature\Community;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ListingTest extends CommunityTestCase
{
    public function test_price_is_required(): void
    {
        $seller = $this->writer();

        foreach ([null, 0, -5] as $price) {
            $this->post_($seller, '/listings', $this->listingData(['price' => $price]))->assertUnprocessable()->assertJsonValidationErrors('price', 'errors');
        }
        $this->assertSame(0, DB::table('listings')->count());
    }

    public function test_search_and_filter(): void
    {
        $seller = $this->writer();
        $knalpot = $this->listing($seller, ['title' => 'Knalpot standar', 'price' => 200_000]);
        $helm = $this->listing($seller, ['title' => 'Helm', 'category' => 'aksesori', 'price' => 50_000, 'location' => 'Bandung']);
        $buyer = $this->writer($this->chapterB);
        $ids = fn (string $query) => array_column($this->get_($buyer, "/listings?{$query}")->assertOk()->json('data'), 'id');

        $this->assertSame([$knalpot], $ids('q=knal'));
        $this->assertSame([$helm], $ids('category=aksesori'));
        $this->assertSame([$knalpot], $ids('min_price=100000'));
        $this->assertSame([$helm], $ids('location=band'));
        $this->assertSame([$helm, $knalpot], $ids('sort=price_asc'));
        $this->assertSame([], $ids('q=%25'));
    }

    public function test_listing_expires_after_30_days_without_update(): void
    {
        $seller = $this->writer();
        $buyer = $this->writer();
        $stale = $this->listing($seller);
        $fresh = $this->listing($seller);

        Carbon::setTestNow(now()->addDays(20));
        $this->call_($seller, 'PATCH', "/listings/{$fresh}", ['price' => 140_000])->assertOk();
        Carbon::setTestNow(now()->addDays(10)->addSecond());

        // Benar walau scheduler belum berjalan.
        $this->assertSame([$fresh], array_column($this->get_($buyer, '/listings')->json('data'), 'id'));
        $this->get_($buyer, "/listings/{$stale}")->assertNotFound();
        $this->artisan('listings:expire')->assertSuccessful();
        $this->assertDatabaseHas('listings', ['id' => $stale, 'status' => 'ditutup', 'closed_reason' => 'kedaluwarsa']);
        $this->post_($seller, "/listings/{$stale}/renew")->assertOk()->assertJsonPath('data.status', 'aktif');
        $this->assertSame([$fresh, $stale], array_column($this->get_($buyer, '/listings')->json('data'), 'id'));
    }

    public function test_sold_listing_cannot_be_sold_again(): void
    {
        $seller = $this->writer();
        $id = $this->listing($seller);

        $this->post_($this->writer(), "/listings/{$id}/sold")->assertForbidden();
        $this->post_($seller, "/listings/{$id}/sold")->assertOk()->assertJsonPath('data.status', 'terjual');
        $soldAt = DB::table('listings')->value('sold_at');
        Carbon::setTestNow(now()->addHour());

        foreach (['sold', 'close', 'renew'] as $action) {
            $this->post_($seller, "/listings/{$id}/{$action}")->assertStatus(409)->assertJsonPath('code', 'listing_not_active');
        }
        $this->assertSame($soldAt, DB::table('listings')->value('sold_at'));
    }

    public function test_closed_by_owner_cannot_be_renewed(): void
    {
        $seller = $this->writer();
        $id = $this->listing($seller);

        $this->post_($seller, "/listings/{$id}/close")->assertOk()->assertJsonPath('data.status', 'ditutup');
        $this->post_($seller, "/listings/{$id}/renew")->assertStatus(409);
    }

    public function test_active_listing_cannot_be_renewed(): void
    {
        $seller = $this->writer();
        $id = $this->listing($seller);

        $this->post_($seller, "/listings/{$id}/renew")->assertStatus(409)->assertJsonPath('code', 'listing_not_active');
    }

    public function test_seller_cannot_set_partner_labels(): void
    {
        $seller = $this->writer();

        $response = $this->post_($seller, '/listings', $this->listingData(['partner_verified' => true, 'paid' => true, 'verified' => false]))->assertCreated();
        $response->assertJsonPath('data.seller.verified', true)->assertJsonMissingPath('data.partner_verified')->assertJsonMissingPath('data.paid');
    }

    public function test_duplicate_active_listing_is_rejected(): void
    {
        $seller = $this->writer();
        $this->listing($seller, ['title' => 'Jok Nouvo']);

        $this->post_($seller, '/listings', $this->listingData(['title' => 'jok nouvo']))->assertStatus(409)->assertJsonPath('code', 'duplicate_listing');
    }

    public function test_whatsapp_contact_is_optional_and_hidden_from_blocked_users(): void
    {
        $seller = $this->writer();
        $buyer = $this->writer();
        $id = $this->listing($seller, ['whatsapp' => '081234567890']);

        $this->get_($buyer, "/listings/{$id}")->assertOk()->assertJsonPath('data.whatsapp_url', 'https://wa.me/6281234567890');
        $this->call_($seller, 'PUT', "/me/blocks/{$buyer->memberProfile->id}")->assertNoContent();
        $this->get_($buyer, "/listings/{$id}")->assertOk()->assertJsonPath('data.whatsapp_url', null);
        $this->post_($seller, '/listings', $this->listingData(['whatsapp' => '12345']))->assertUnprocessable();
    }

    public function test_hidden_listing_disappears(): void
    {
        $seller = $this->writer();
        $buyer = $this->writer($this->chapterB);
        $id = $this->listing($seller);

        $this->post_($this->moderator($this->chapterB), "/listings/{$id}/hide", ['reason' => 'x'])->assertForbidden();
        $this->post_($this->moderator($this->chapterA), "/listings/{$id}/hide", ['reason' => 'Harga palsu.', 'violation_category' => 'tanpa_harga'])->assertOk();
        $this->get_($buyer, "/listings/{$id}")->assertNotFound();
        $this->assertSame([], $this->get_($buyer, '/listings')->json('data'));
        $this->call_($seller, 'PATCH', "/listings/{$id}", ['price' => 1000])->assertStatus(409)->assertJsonPath('code', 'content_hidden');
        $this->assertSame(1, $this->get_($seller, '/me/listings')->json('meta.total'));
        $this->assertDatabaseHas('content_violations', ['target_type' => 'listing', 'target_id' => $id, 'category' => 'tanpa_harga']);
    }
}
