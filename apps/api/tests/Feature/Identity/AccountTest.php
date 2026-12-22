<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Actions\ResolveSocialLogin;
use App\Modules\Identity\Enums\IdentityProvider;
use App\Modules\Identity\Models\UserIdentity;
use App\Modules\Identity\VerifiedIdentity;
use App\Modules\Membership\Models\MemberProfile;
use App\Support\DomainError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    private function google(string $id, string $email, bool $verified = true): VerifiedIdentity
    {
        return new VerifiedIdentity(IdentityProvider::Google, $id, $email, $verified, 'Akun Contoh');
    }

    public function test_a_user_can_exist_without_a_member_profile(): void
    {
        $user = User::factory()->create();

        $this->assertNull($user->memberProfile);
    }

    public function test_social_login_creates_an_account_but_not_a_member(): void
    {
        $user = app(ResolveSocialLogin::class)->handle($this->google('g-1', 'sosial@example.test'));

        $this->assertNull($user->password);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame(0, MemberProfile::count());
        $this->assertSame(1, $user->identities()->count());
    }

    public function test_social_login_returns_the_same_account_next_time(): void
    {
        $first = app(ResolveSocialLogin::class)->handle($this->google('g-1', 'sosial@example.test'));
        $second = app(ResolveSocialLogin::class)->handle($this->google('g-1', 'sosial@example.test'));

        $this->assertTrue($first->is($second));
        $this->assertSame(1, User::count());
    }

    public function test_the_same_email_never_merges_accounts(): void
    {
        User::factory()->create(['email' => 'sama@example.test']);

        try {
            app(ResolveSocialLogin::class)->handle($this->google('g-2', 'SAMA@example.test'));
            $this->fail('Login sosial seharusnya ditolak.');
        } catch (DomainError $e) {
            $this->assertSame('account_link_required', $e->errorCode);
        }

        $this->assertSame(1, User::count());
        $this->assertSame(0, UserIdentity::count());
    }

    public function test_email_is_unique_regardless_of_case(): void
    {
        User::factory()->create(['email' => 'sama@example.test']);

        $this->assertRejectedByDatabase('users_email_lower_unique', function () {
            \DB::table('users')->insert(['name' => 'X', 'email' => 'Sama@Example.test']);
        });
    }
}
