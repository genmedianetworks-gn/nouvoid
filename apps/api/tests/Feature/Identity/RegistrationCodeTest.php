<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Mail\AccountMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RegistrationCodeTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = ['name' => 'Akun Contoh', 'email' => 'Baru@example.test', 'password' => 'rahasia-uji-123', 'privacy_accepted' => true, 'form_ms' => 5000];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 10:00:00 Asia/Jakarta');
        Mail::fake();
    }

    private function lastCode(): ?string
    {
        return Mail::queued(AccountMail::class)->last()?->code;
    }

    private function verifyCode(string $code, string $email = 'baru@example.test')
    {
        return $this->postJson('/api/v1/auth/verify-email', ['email' => $email, 'code' => $code, 'device_name' => 'uji']);
    }

    public function test_an_account_exists_only_after_the_emailed_code(): void
    {
        $this->postJson('/api/v1/auth/register', self::ACCOUNT)->assertStatus(202);
        $this->assertSame(0, User::query()->count());
        $code = $this->lastCode();

        $token = $this->verifyCode($code)->assertCreated()->json('data.token');

        $user = User::query()->sole();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->memberProfile);
        $this->withToken($token)->getJson('/api/v1/me/permissions')->assertOk()->assertJsonCount(0, 'data');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => 'baru@example.test', 'password' => 'rahasia-uji-123', 'device_name' => 'uji'])->assertOk();
        $this->verifyCode($code)->assertStatus(422);
    }

    public function test_an_existing_email_gets_the_same_answer_and_no_code(): void
    {
        User::factory()->create(['email' => 'baru@example.test']);

        $taken = $this->postJson('/api/v1/auth/register', self::ACCOUNT)->assertStatus(202)->getContent();

        $this->assertNull($this->lastCode());
        $this->assertSame($taken, $this->postJson('/api/v1/auth/register', ['email' => 'lain@example.test'] + self::ACCOUNT)->getContent());
        $this->verifyCode('000000')->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    }

    public function test_codes_expire_and_wrong_guesses_are_limited(): void
    {
        $this->postJson('/api/v1/auth/register', self::ACCOUNT)->assertStatus(202);
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach (range(1, 5) as $i) {
            $this->verifyCode($wrong)->assertStatus(422)->assertJsonPath('code', 'invalid_code');
        }
        $this->verifyCode($code)->assertStatus(422)->assertJsonPath('code', 'too_many_attempts');

        // Kirim ulang dalam semenit diabaikan.
        $this->postJson('/api/v1/auth/register', self::ACCOUNT)->assertStatus(202);
        Mail::assertQueuedCount(1);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->postJson('/api/v1/auth/register', self::ACCOUNT)->assertStatus(202);
        Carbon::setTestNow(now()->addMinutes(16));
        $this->verifyCode($this->lastCode())->assertStatus(422)->assertJsonPath('code', 'code_expired');
        $this->assertSame(0, User::query()->count());
    }

    public function test_a_forgotten_password_is_replaced_with_a_code(): void
    {
        $user = User::factory()->create(['email' => 'lama@example.test']);
        $user->createToken('lama');

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'tidak-ada@example.test'])->assertStatus(202);
        Mail::assertNothingQueued();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'lama@example.test'])->assertStatus(202);

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'lama@example.test', 'code' => $this->lastCode(), 'password' => 'password-baru-uji', 'device_name' => 'uji',
        ])->assertOk();

        $this->assertSame(1, $user->tokens()->count());
        $this->postJson('/api/v1/auth/login', ['email' => 'lama@example.test', 'password' => 'password-baru-uji', 'device_name' => 'uji'])->assertOk();
    }
}
