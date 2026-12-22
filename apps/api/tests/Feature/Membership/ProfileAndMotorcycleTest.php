<?php

namespace Tests\Feature\Membership;

use App\Models\User;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\Motorcycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileAndMotorcycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_get_401(): void
    {
        $this->getJson('/api/v1/me/profile')->assertUnauthorized();
        $this->getJson('/api/v1/me/motorcycles')->assertUnauthorized();
    }

    public function test_an_account_without_a_member_profile_has_no_profile_or_motorcycles(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/me/profile')->assertNotFound()->assertJsonPath('code', 'member_profile_not_found');
        $this->postJson('/api/v1/me/motorcycles', ['variant' => 'Nouvo Z', 'year' => 2010])
            ->assertNotFound()->assertJsonPath('code', 'member_profile_not_found');
        $this->assertSame(0, Motorcycle::count());
    }

    public function test_profile_update_changes_only_name_and_city(): void
    {
        $mine = MemberProfile::factory()->create(['member_number' => 'DEMO-0001', 'status' => 'pending']);
        $theirs = MemberProfile::factory()->create(['full_name' => 'Orang Lain']);
        Sanctum::actingAs($mine->user);

        $this->patchJson('/api/v1/me/profile', [
            'full_name' => 'Nama Baru', 'city' => 'Bandung',
            'member_number' => 'DEMO-9999', 'status' => 'aktif', 'type' => 'privater', 'user_id' => $theirs->user_id,
        ])->assertOk()->assertJsonPath('data.full_name', 'Nama Baru')->assertJsonPath('data.member_number', 'DEMO-0001');

        $mine->refresh();
        $this->assertSame('pending', $mine->status->value);
        $this->assertSame('anggota_chapter', $mine->type->value);
        $this->assertSame('Orang Lain', $theirs->refresh()->full_name);
    }

    public function test_a_member_manages_their_own_motorcycles(): void
    {
        $member = MemberProfile::factory()->create();
        Sanctum::actingAs($member->user);

        $id = $this->postJson('/api/v1/me/motorcycles', ['variant' => 'Nouvo Z', 'year' => 2010, 'color' => 'Biru'])
            ->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/me/motorcycles/{$id}", ['color' => 'Hitam'])->assertOk()->assertJsonPath('data.color', 'Hitam');
        $this->getJson('/api/v1/me/motorcycles')->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson("/api/v1/me/motorcycles/{$id}")->assertNoContent();
        $this->getJson('/api/v1/me/motorcycles')->assertJsonCount(0, 'data');
        $this->assertSoftDeleted('motorcycles', ['id' => $id]);
    }

    public function test_another_users_motorcycle_is_invisible_and_untouchable(): void
    {
        $theirs = Motorcycle::factory()->create(['color' => 'Merah']);
        Sanctum::actingAs(MemberProfile::factory()->create()->user);

        $this->getJson('/api/v1/me/motorcycles')->assertJsonCount(0, 'data');
        $this->patchJson("/api/v1/me/motorcycles/{$theirs->id}", ['color' => 'Hitam'])->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->deleteJson("/api/v1/me/motorcycles/{$theirs->id}")->assertNotFound();

        $this->assertSame('Merah', $theirs->refresh()->color);
        $this->assertNotSoftDeleted($theirs);
    }

    public function test_policies_only_allow_the_owner(): void
    {
        $motorcycle = Motorcycle::factory()->create();
        $stranger = User::factory()->create();

        $this->assertTrue($motorcycle->memberProfile->user->can('update', $motorcycle));
        $this->assertTrue($motorcycle->memberProfile->user->can('update', $motorcycle->memberProfile));
        $this->assertFalse($stranger->can('update', $motorcycle));
        $this->assertFalse($stranger->can('view', $motorcycle->memberProfile));
    }

    public function test_motorcycle_year_is_validated(): void
    {
        Sanctum::actingAs(MemberProfile::factory()->create()->user);

        $this->postJson('/api/v1/me/motorcycles', ['variant' => 'Nouvo', 'year' => 1990])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }
}
