<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_public_list_exposes_only_safe_fields(): void
    {
        $national = Organization::factory()->nasional()->create(['legal_number' => 'LEGAL-RAHASIA']);
        $regional = Organization::factory()->regional($national)->create();
        $chapter = Organization::factory()->chapter($regional)->create([
            'status' => 'menunggak', 'status_reason' => 'ALASAN-RAHASIA',
        ]);
        MemberProfile::factory()->create(['full_name' => 'NAMA-RAHASIA']);

        $response = $this->getJson('/api/v1/organizations?type=chapter')->assertOk()->assertExactJson([
            'data' => [[
                'id' => $chapter->id, 'type' => 'chapter', 'name' => $chapter->name, 'region' => $chapter->region,
                'status' => 'aktif',
                'parent' => ['id' => $regional->id, 'type' => 'regional', 'name' => $regional->name],
            ]],
            'meta' => ['current_page' => 1, 'per_page' => 20, 'total' => 1, 'last_page' => 1],
        ]);

        $all = $this->getJson('/api/v1/organizations')->getContent().$response->getContent();
        foreach (['RAHASIA', 'menunggak', 'status_reason', 'legal_number', 'fee', 'biaya', 'iuran'] as $leak) {
            $this->assertStringNotContainsString($leak, $all);
        }
    }

    public function test_organizations_that_are_not_running_are_hidden(): void
    {
        $regional = Organization::factory()->regional()->create();

        foreach (['diajukan', 'menunggu_bayar', 'ditangguhkan', 'nonaktif'] as $status) {
            $hidden = Organization::factory()->chapter($regional)->create(['status' => $status, 'status_reason' => 'alasan']);
            $this->getJson("/api/v1/organizations/{$hidden->id}")->assertNotFound()->assertJsonPath('code', 'not_found');
        }

        $this->getJson('/api/v1/organizations?type=chapter')->assertJsonCount(0, 'data');
    }

    public function test_show_filters_and_bad_input(): void
    {
        $chapter = Organization::factory()->chapter()->create();

        $this->getJson("/api/v1/organizations/{$chapter->id}")->assertOk()->assertJsonPath('data.id', $chapter->id);
        $this->getJson("/api/v1/organizations?parent_id={$chapter->parent_id}")->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/organizations?type=lain')->assertStatus(422);
        $this->getJson('/api/v1/organizations?per_page=1000')->assertStatus(422);
        $this->getJson('/api/v1/organizations/99999999999999999999')->assertNotFound();
    }

    public function test_an_account_without_a_board_role_cannot_see_the_status_reason(): void
    {
        $chapter = Organization::factory()->chapter()->create();

        $this->assertFalse(User::factory()->create()->can('viewStatusReason', $chapter));
    }
}
