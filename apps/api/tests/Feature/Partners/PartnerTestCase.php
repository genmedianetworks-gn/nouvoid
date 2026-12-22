<?php

namespace Tests\Feature\Partners;

use App\Models\User;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;
use App\Modules\Partners\Models\Partner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Finance\FinanceTestCase;

abstract class PartnerTestCase extends FinanceTestCase
{
    private int $sequence = 0;

    private ?User $staffUser = null;

    private ?User $treasurerUser = null;

    protected function tearDown(): void
    {
        Storage::disk('local')->deleteDirectory('media');
        parent::tearDown();
    }

    protected function staff(): User
    {
        return $this->staffUser ??= $this->officer($this->national, 'divisi_mitra', OrgUnit::query()->create([
            'organization_id' => $this->national->id, 'name' => 'Divisi mitra', 'function' => 'mitra',
        ]));
    }

    protected function treasurer(): User
    {
        return $this->treasurerUser ??= $this->officer($this->national, 'bendahara_pusat');
    }

    /** Akun usaha tanpa keanggotaan, atau anggota. */
    protected function account_(bool $member = false): User
    {
        $user = $member ? $this->member()->user : User::factory()->create();
        DB::table('community_rule_acceptances')->insertOrIgnore(['user_id' => $user->id, 'version' => '1', 'accepted_at' => now()]);

        return $user;
    }

    protected function memberUser(?Organization $home = null): User
    {
        $user = $this->member($home)->user;
        DB::table('community_rule_acceptances')->insertOrIgnore(['user_id' => $user->id, 'version' => '1', 'accepted_at' => now()]);

        return $user;
    }

    protected function api(?User $user, string $method, string $path, array $data = [], ?string $key = null): TestResponse
    {
        if ($user === null) {
            $this->app['auth']->forgetGuards();
        } else {
            Sanctum::actingAs($user);
        }
        $this->sequence++;

        return $this->json($method, "/api/v1{$path}", $data, ['Idempotency-Key' => $key ?? "mitra-{$this->sequence}"]);
    }

    protected function upload(User $user, string $path, array $data): TestResponse
    {
        Sanctum::actingAs($user);
        $this->sequence++;

        return $this->post("/api/v1{$path}", $data, ['Accept' => 'application/json', 'Idempotency-Key' => "unggah-{$this->sequence}"]);
    }

    protected function applicationData(string $kind = 'bengkel', ?Organization $regional = null): array
    {
        return [
            'kind' => $kind, 'regional_id' => ($regional ?? $this->west)->id, 'business_name' => 'Usaha Contoh '.++$this->sequence,
            'address' => 'Jalan Contoh 1', 'maps_url' => 'https://maps.example.com/x', 'hours' => '09.00-17.00',
            'services' => 'Servis ringan', 'whatsapp' => '081200000000',
        ];
    }

    protected function documents(User $owner, int $partner, string $kind): void
    {
        foreach ($kind === 'bengkel' ? ['ktp', 'tampak_depan', 'area_kerja'] : ['ktp', 'stok'] as $type) {
            $this->upload($owner, "/me/partners/{$partner}/documents", ['type' => $type, 'image' => $this->proof(7)])->assertCreated();
        }
    }

    protected function apply(User $owner, string $kind = 'bengkel', ?Organization $regional = null, bool $documents = true): Partner
    {
        $id = $this->api($owner, 'POST', '/me/partners', $this->applicationData($kind, $regional))->assertCreated()->json('data.id');
        if ($documents) {
            $this->documents($owner, $id, $kind);
        }

        return Partner::query()->findOrFail($id);
    }

    protected function subscribe(Partner $partner, string $code, ?string $key = null): TestResponse
    {
        return $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/subscriptions", ['package_code' => $code, 'terms_accepted' => true], $key);
    }

    protected function approve(Partner $partner): TestResponse
    {
        return $this->api($this->staff(), 'POST', "/partners/{$partner->id}/approve");
    }

    protected function payInvoice(Partner $partner, int $invoiceId): int
    {
        $invoice = Invoice::query()->findOrFail($invoiceId);

        return $this->pay($partner->owner, $invoice, ['transferred_on' => Carbon::now('Asia/Jakarta')->toDateString()], $this->proof(++$this->sequence))
            ->assertCreated()->json('data.id');
    }

    protected function settle(Partner $partner, int $invoiceId): void
    {
        $this->verify($this->treasurer(), $this->payInvoice($partner, $invoiceId))->assertOk();
    }

    protected function invoiceIdOf(Partner $partner): ?int
    {
        return $partner->subscriptions()->whereNotNull('invoice_id')->reorder()->orderByDesc('id')->value('invoice_id');
    }

    /** Mitra yang sudah diperiksa, membayar, dan aktif. */
    protected function active(string $code = 'terverifikasi', string $kind = 'bengkel', ?User $owner = null, ?Organization $regional = null): Partner
    {
        $partner = $this->apply($owner ?? $this->account_(), $kind, $regional);
        $this->subscribe($partner, $code)->assertCreated();
        $this->approve($partner)->assertOk();
        $this->settle($partner, $this->invoiceIdOf($partner));

        return $partner->refresh();
    }

    protected function category(bool $bengkel = true, bool $toko = false): ForumCategory
    {
        $category = ForumCategory::query()->create([
            'organization_id' => $this->national->id, 'organization_type' => 'nasional', 'name' => 'Kategori '.++$this->sequence, 'visibility' => 'anggota',
        ]);
        $category->forceFill(['relevant_bengkel' => $bengkel, 'relevant_toko' => $toko])->save();

        return $category;
    }

    protected function thread(User $author, ForumCategory $category): int
    {
        return $this->api($author, 'POST', "/forum/categories/{$category->id}/threads", ['title' => 'Topik '.++$this->sequence, 'body' => 'Isi contoh.'])
            ->assertCreated()->json('data.id');
    }

    protected function listingData(array $extra = []): array
    {
        return $extra + [
            'category' => 'sparepart', 'title' => 'Barang '.++$this->sequence, 'description' => 'Kondisi baik.',
            'price' => 100_000, 'condition' => 'baru', 'location' => 'Kota Contoh',
        ];
    }

    protected function review(Partner $partner, User $user, int $rating = 5): TestResponse
    {
        return $this->api($user, 'POST', "/partners/{$partner->id}/reviews", ['rating' => $rating, 'body' => 'Ulasan contoh.']);
    }

    protected function travel_(string $moment): void
    {
        Carbon::setTestNow(Carbon::parse($moment, 'Asia/Jakarta'));
    }
}
