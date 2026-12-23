<?php

namespace Tests\Feature\Hardening;

use App\Models\User;
use App\Modules\Partners\Actions\Engagement;
use App\Modules\Partners\Models\Partner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SessionAndBotTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'sandi-lama-123';

    private function as_(string $token, string $path, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson("/api/v1{$path}", $data, ['Authorization' => "Bearer {$token}"]);
    }

    private function me(string $token): int
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson('/api/v1/me', ['Authorization' => "Bearer {$token}"])->status();
    }

    public function test_ganti_password_mencabut_sesi_perangkat_lain(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);
        $here = $user->createToken('hp', ['*'], now()->addDay())->plainTextToken;
        $there = $user->createToken('laptop', ['*'], now()->addDay())->plainTextToken;

        $this->as_($here, '/auth/change-password', ['current_password' => 'salah-sekali', 'password' => 'sandi-baru-456'])->assertStatus(422);
        $this->assertSame(200, $this->me($there));

        $this->as_($here, '/auth/change-password', ['current_password' => self::PASSWORD, 'password' => 'sandi-baru-456'])->assertNoContent();

        $this->assertSame(200, $this->me($here));
        $this->assertSame(401, $this->me($there));
        $this->assertDatabaseHas('audit_logs', ['action' => 'account.password_changed']);
    }

    public function test_keluar_dari_semua_perangkat(): void
    {
        $user = User::factory()->create();
        $here = $user->createToken('hp', ['*'], now()->addDay())->plainTextToken;
        $there = $user->createToken('laptop', ['*'], now()->addDay())->plainTextToken;

        $this->as_($here, '/auth/logout-all')->assertNoContent();

        $this->assertSame(401, $this->me($here));
        $this->assertSame(401, $this->me($there));
    }

    public function test_token_kedaluwarsa_ditolak_dan_dipangkas(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('hp', ['*'], now()->subDays(2))->plainTextToken;

        $this->assertSame(401, $this->me($token));
        $this->artisan('sanctum:prune-expired --hours=24')->assertSuccessful();
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_formulir_publik_menolak_kiriman_bot(): void
    {
        Mail::fake();
        $account = ['name' => 'Akun Contoh', 'email' => 'bot@example.test', 'password' => 'rahasia-uji-123', 'privacy_accepted' => true];

        foreach ([[], ['form_ms' => 200], ['form_ms' => 5000, 'website' => 'http://spam.example']] as $trap) {
            $this->postJson('/api/v1/auth/register', $account + $trap)->assertStatus(422)->assertJsonPath('code', 'bot_suspected');
        }
        Mail::assertNothingQueued();
        $this->postJson('/api/v1/auth/register', $account + ['form_ms' => 5000])->assertStatus(202);
    }

    public function test_login_berulang_ditahan(): void
    {
        $body = ['email' => 'tidak@ada.test', 'password' => 'salah-sekali', 'device_name' => 'uji'];
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', $body)->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', $body)->assertStatus(429);
    }

    public function test_keputusan_uang_beruntun_ditahan(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('hp', ['*'], now()->addDay())->plainTextToken;
        for ($i = 0; $i < 30; $i++) {
            $this->as_($token, '/payments/999999/verify')->assertNotFound();
        }
        $this->as_($token, '/payments/999999/verify')->assertStatus(429);
    }

    public function test_kunjungan_bot_ke_profil_mitra_tidak_dihitung(): void
    {
        $partner = new Partner;
        $partner->status = 'lolos';
        $partner->id = 1;
        $partner->owner_user_id = 1;
        foreach (['', 'Googlebot/2.1', 'curl/8.0', 'HeadlessChrome/120'] as $agent) {
            request()->headers->set('User-Agent', $agent);
            app(Engagement::class)->view($partner, null, 'langsung');
        }

        $this->assertSame(0, DB::table('partner_events')->count());
    }
}
