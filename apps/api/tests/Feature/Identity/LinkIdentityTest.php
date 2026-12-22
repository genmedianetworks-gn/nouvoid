<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Actions\LinkIdentity;
use App\Modules\Identity\Enums\IdentityProvider;
use App\Modules\Identity\Models\UserIdentity;
use App\Modules\Identity\VerifiedIdentity;
use App\Support\DomainError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LinkIdentityTest extends TestCase
{
    use RefreshDatabase;

    private function identity(string $id = 'a-1', IdentityProvider $provider = IdentityProvider::Apple): VerifiedIdentity
    {
        return new VerifiedIdentity($provider, $id, 'relay@example.test', true, null);
    }

    private function assertDomainError(string $code, \Closure $call): void
    {
        try {
            $call();
            $this->fail("Seharusnya gagal dengan {$code}.");
        } catch (DomainError $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    public function test_a_signed_in_user_links_an_identity_once(): void
    {
        $user = User::factory()->create();

        $first = app(LinkIdentity::class)->handle($user, $this->identity());
        $again = app(LinkIdentity::class)->handle($user, $this->identity());

        $this->assertTrue($first->is($again));
        $this->assertSame(1, UserIdentity::count());
    }

    public function test_one_social_identity_cannot_belong_to_two_users(): void
    {
        [$a, $b] = User::factory()->count(2)->create();
        app(LinkIdentity::class)->handle($a, $this->identity());

        $this->assertDomainError('identity_already_linked', fn () => app(LinkIdentity::class)->handle($b, $this->identity()));

        $this->assertRejectedByDatabase('user_identities_provider_provider_user_id_unique', function () use ($b) {
            DB::table('user_identities')->insert([
                'user_id' => $b->id, 'provider' => 'apple', 'provider_user_id' => 'a-1', 'linked_at' => now(),
            ]);
        });
    }

    public function test_one_account_holds_one_identity_per_provider(): void
    {
        $user = User::factory()->create();
        app(LinkIdentity::class)->handle($user, $this->identity('a-1'));

        $this->assertDomainError('provider_already_linked', fn () => app(LinkIdentity::class)->handle($user, $this->identity('a-2')));
    }

    public function test_only_google_and_apple_are_accepted(): void
    {
        $user = User::factory()->create();

        $this->assertRejectedByDatabase('user_identities_provider_check', function () use ($user) {
            DB::table('user_identities')->insert([
                'user_id' => $user->id, 'provider' => 'facebook', 'provider_user_id' => 'f-1', 'linked_at' => now(),
            ]);
        });
    }
}
