<?php

namespace Tests\Feature;

use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Database\Seeders\LocalDemoSeeder;
use Database\Seeders\NationalOrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeding_twice_keeps_one_national_organization(): void
    {
        $this->seed();
        $this->seed();

        $this->assertSame('Yamaha Nouvo Indonesia', Organization::where('type', 'nasional')->sole()->name);
    }

    public function test_demo_data_is_local_only(): void
    {
        $this->seed();

        $this->assertSame(0, MemberProfile::count());
    }

    public function test_demo_data_is_idempotent_on_local(): void
    {
        $this->app['env'] = 'local';
        $this->seed(NationalOrganizationSeeder::class);
        $this->seed(LocalDemoSeeder::class);
        $this->seed(LocalDemoSeeder::class);

        $this->assertSame(2, MemberProfile::count());
        $this->assertSame(4, Organization::count());
    }
}
