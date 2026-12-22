<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Membership\Actions\JoinChapter;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MeTest extends TestCase
{
    use RefreshDatabase;

    public function test_me_rejects_guests(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_me_shows_a_plain_account_without_secrets(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'phone' => null,
                'email_verified' => true, 'providers' => [], 'member' => null,
            ]]);
    }

    public function test_me_summarises_the_membership(): void
    {
        $chapter = Organization::factory()->chapter()->create(['status' => 'menunggak', 'status_reason' => 'rahasia']);
        $member = MemberProfile::factory()->create(['member_number' => 'DEMO-0001']);
        app(JoinChapter::class)->handle($member, $chapter, now());
        Sanctum::actingAs($member->user);

        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.member', [
            'member_number' => 'DEMO-0001', 'type' => 'anggota_chapter', 'status' => 'aktif',
            'organization' => ['id' => $chapter->id, 'type' => 'chapter', 'name' => $chapter->name, 'status' => 'aktif'],
        ]);
    }
}
