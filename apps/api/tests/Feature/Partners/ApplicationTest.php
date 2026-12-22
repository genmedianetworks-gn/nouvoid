<?php

namespace Tests\Feature\Partners;

use App\Modules\Finance\Models\Invoice;
use App\Modules\Partners\Models\PartnerSubscription;
use Illuminate\Support\Facades\DB;

class ApplicationTest extends PartnerTestCase
{
    public function test_public_packages_show_yearly_and_monthly_price_and_stored_limits(): void
    {
        $data = collect($this->api(null, 'GET', '/partner-packages')->assertOk()->json('data'))->keyBy('code');

        $this->assertSame([99_000, 199_000, 349_000, 699_000], $data->pluck('price_yearly')->all());
        $this->assertSame([8_250, 16_583, 29_083, 58_250], $data->pluck('price_monthly_equivalent')->all());
        $benefit = fn (string $code, string $key) => collect($data[$code]['benefits'])->firstWhere('key', $key)['value'];
        $this->assertSame([10, 50, 'tanpa batas', 'tanpa batas'], $data->keys()->map(fn ($c) => $benefit($c, 'active_listings'))->all());
        $this->assertSame([5, 10, 15, 15], $data->keys()->map(fn ($c) => $benefit($c, 'photos_per_listing'))->all());
        $this->assertSame([0, 2, 6, 8], $data->keys()->map(fn ($c) => $benefit($c, 'pins_per_month'))->all());
        $this->assertSame([0, 0, 1, 0], $data->keys()->map(fn ($c) => $benefit($c, 'category_banners_per_month'))->all());
    }

    public function test_new_package_is_only_a_row_and_old_price_stays_on_paid_subscriptions(): void
    {
        $partner = $this->active();
        DB::table('partner_packages')->insert([
            'code' => 'terverifikasi', 'name' => 'Terverifikasi', 'rank' => 1, 'price' => 120_000,
            'benefits' => DB::table('partner_packages')->where('code', 'terverifikasi')->value('benefits'), 'effective_from' => '2026-12-22',
        ]);

        $this->assertSame(120_000, $this->api(null, 'GET', '/partner-packages')->json('data.0.price_yearly'));
        $this->assertSame(99_000, $partner->current()->price_snapshot);
        $this->assertRejectedByDatabase('versi paket', fn () => DB::table('partner_packages')->where('code', 'pro')->update(['price' => 1]));
    }

    public function test_non_member_partner_gets_no_organization_rights(): void
    {
        $partner = $this->active();
        $owner = $partner->owner;

        $this->assertNull($owner->memberProfile);
        $this->assertSame(0, DB::table('org_members')->count() - DB::table('org_members')->whereIn('member_profile_id', DB::table('member_profiles')->select('id'))->count());
        $this->api($owner, 'GET', '/listings')->assertForbidden()->assertJsonPath('code', 'membership_required');
        $this->api($owner, 'GET', '/forum/categories')->assertForbidden();
        $this->api($owner, 'GET', '/partner-review-queue')->assertForbidden();
        $this->assertSame([], $this->api($owner, 'GET', '/me/permissions')->assertOk()->json('data'));
    }

    public function test_only_bengkel_or_toko(): void
    {
        $owner = $this->account_();

        $this->api($owner, 'POST', '/me/partners', ['kind' => 'kafe'] + $this->applicationData())->assertUnprocessable();
        $partner = $this->apply($owner, documents: false);
        $this->assertRejectedByDatabase('partners_kind_check', fn () => DB::table('partners')->where('id', $partner->id)->update(['kind' => 'kafe']));
    }

    public function test_unchecked_documents_never_reach_payment(): void
    {
        $partner = $this->apply($this->account_(), documents: false);
        $this->subscribe($partner, 'pro')->assertUnprocessable()->assertJsonPath('code', 'documents_incomplete');

        $this->documents($partner->owner, $partner->id, 'bengkel');
        $this->subscribe($partner, 'pro')->assertCreated()->assertJsonPath('data.pending.status', 'pemeriksaan_berkas');
        $this->assertSame(0, Invoice::query()->count());

        $this->approve($partner)->assertOk()->assertJsonPath('data.status', 'lolos');
        $this->assertSame(199_000, Invoice::query()->sole()->amount);
        $this->assertSame($this->national->id, Invoice::query()->sole()->organization_id);
    }

    public function test_application_without_transfer_proof_is_not_processed(): void
    {
        $partner = $this->apply($this->account_());
        $this->subscribe($partner, 'pro');
        $this->approve($partner);
        $invoice = $this->invoiceIdOf($partner);

        $this->api($partner->owner, 'POST', "/invoices/{$invoice}/payments", ['amount' => 199_000, 'transferred_on' => '2026-12-20'])
            ->assertUnprocessable();
        $this->assertSame('menunggu_bayar', PartnerSubscription::query()->sole()->status);
        $this->assertNull($partner->refresh()->current());
    }

    public function test_package_is_active_right_after_verification_for_twelve_months(): void
    {
        $partner = $this->apply($this->account_());
        $this->subscribe($partner, 'pro');
        $this->approve($partner);
        $payment = $this->payInvoice($partner, $this->invoiceIdOf($partner));
        $this->assertNull($partner->refresh()->current());

        $this->travel_('2028-02-29 09:00');
        $this->verify($this->treasurer(), $payment)->assertOk();

        $subscription = $partner->refresh()->current();
        $this->assertSame('2028-02-29 09:00', $subscription->activated_at->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));
        $this->assertSame('2029-02-28 09:00', $subscription->ends_at->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));
        $this->assertSame('Mitra Terverifikasi', $partner->badge()['label']);
        $this->assertTrue($partner->badge()['paid']);
        $this->assertSame(199_000, (int) DB::table('ledger_entries')->where('category', 'langganan_mitra')->sum('amount'));
    }

    public function test_documents_stay_private_and_nobody_reviews_their_own_business(): void
    {
        $partner = $this->apply($this->account_());
        $this->subscribe($partner, 'pro');

        $this->api($this->officer($this->chapterA, 'bendahara_chapter'), 'GET', '/partner-review-queue')->assertForbidden();
        $this->api($this->account_(), 'GET', "/me/partners/{$partner->id}")->assertNotFound();
        $regional = $this->api($this->officer($this->west, 'ketua_regional'), 'GET', '/partner-review-queue')->assertOk();
        $this->assertSame([], $regional->json('data.applications.0.documents'));
        $this->assertCount(3, $this->api($this->staff(), 'GET', '/partner-review-queue')->json('data.applications.0.documents'));
        $this->assertArrayNotHasKey('documents', $this->api(null, 'GET', '/partners/'.$this->active()->id)->json('data'));

        $own = $this->apply($this->staff(), 'toko');
        $this->subscribe($own, 'pro');
        $this->approve($own)->assertForbidden()->assertJsonPath('code', 'self_review');
    }

    public function test_regional_only_gives_input_for_its_own_region(): void
    {
        $partner = $this->apply($this->account_(), documents: false);

        $this->api($this->officer($this->east, 'ketua_regional'), 'POST', "/partners/{$partner->id}/regional-input", ['note' => 'x'])->assertNotFound();
        $head = $this->officer($this->west, 'ketua_regional');
        $this->api($head, 'POST', "/partners/{$partner->id}/regional-input", ['note' => 'Usaha dikenal.'])->assertOk();
        $this->api($head, 'POST', "/partners/{$partner->id}/approve")->assertForbidden();
    }

    public function test_changing_address_holds_the_badge_until_reverified(): void
    {
        $partner = $this->active();

        $this->api($partner->owner, 'PATCH', "/me/partners/{$partner->id}", ['address' => 'Jalan Baru 2'])->assertOk()->assertJsonPath('data.badge', null);
        $this->approve($partner)->assertOk();
        $this->assertNotNull($partner->refresh()->badge());
    }
}
