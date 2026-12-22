<?php

namespace Tests\Feature\Membership;

use App\Modules\Membership\Models\MemberProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_database_rejects_a_duplicate_member_number_ignoring_case(): void
    {
        MemberProfile::factory()->create(['member_number' => 'DEMO-0001']);

        $this->assertRejectedByDatabase('member_profiles_member_number_unique', function () {
            MemberProfile::factory()->create(['member_number' => 'demo-0001']);
        });
    }

    public function test_an_active_member_needs_a_number_but_a_pending_one_does_not(): void
    {
        MemberProfile::factory()->count(2)->create(['status' => 'pending', 'member_number' => null]);

        $this->assertRejectedByDatabase('member_profiles_number_when_active', function () {
            MemberProfile::factory()->create(['status' => 'aktif', 'member_number' => null]);
        });
    }
}
