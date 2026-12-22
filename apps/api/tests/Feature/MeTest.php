<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeTest extends TestCase
{
    use RefreshDatabase;

    public function test_me_rejects_guests(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_me_accepts_a_sanctum_token_and_hides_secrets(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertExactJson([
                'data' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            ]);
    }
}
