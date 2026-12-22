<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $email, string $password = 'password'): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password, 'device_name' => 'test']);
    }

    public function test_login_issues_a_token_that_expires_in_seven_days(): void
    {
        $user = User::factory()->create(['email' => 'masuk@example.test']);

        $token = $this->login('MASUK@example.test')->assertOk()->assertJsonStructure(['data' => ['token', 'expires_at']])
            ->json('data.token');

        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
        $this->travel(8)->days();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_wrong_password_and_unknown_email_look_the_same(): void
    {
        User::factory()->create(['email' => 'masuk@example.test']);

        $wrong = $this->login('masuk@example.test', 'salah')->assertStatus(422)->json();
        $unknown = $this->login('tidakada@example.test', 'salah')->assertStatus(422)->json();

        $this->assertSame('invalid_credentials', $wrong['code']);
        $this->assertSame($wrong, $unknown);
    }

    public function test_an_account_without_a_password_cannot_use_password_login(): void
    {
        User::factory()->create(['email' => 'sosial@example.test', 'password' => null]);

        $this->login('sosial@example.test', 'apa-saja')->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_login_is_rate_limited(): void
    {
        foreach (range(1, 5) as $i) {
            $this->login('limit@example.test', 'salah')->assertStatus(422);
        }

        $this->login('limit@example.test', 'salah')->assertStatus(429)->assertJsonPath('code', 'too_many_requests');
    }

    public function test_validation_errors_use_the_common_shape(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['code', 'message', 'errors' => ['email', 'password', 'device_name']]);
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $user = User::factory()->create();
        $other = $user->createToken('lain')->plainTextToken;
        $current = $user->createToken('ini')->plainTextToken;

        $this->withToken($current)->postJson('/api/v1/auth/logout')->assertNoContent();

        $this->assertSame(1, PersonalAccessToken::count());
        $this->app['auth']->forgetGuards();
        $this->withToken($current)->getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/v1/me')->assertOk();
    }

    public function test_a_non_string_email_is_a_validation_error(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => ['a'], 'password' => 'x', 'device_name' => 'test'])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }

    public function test_one_address_cannot_spray_many_emails(): void
    {
        foreach (range(1, 20) as $i) {
            $this->login("sasaran{$i}@example.test", 'salah')->assertStatus(422);
        }

        $this->login('sasaran21@example.test', 'salah')->assertStatus(429);
    }
}
