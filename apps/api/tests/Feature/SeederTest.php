<?php

namespace Tests\Feature;

use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Role;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Database\Seeders\LocalDemoSeeder;
use Database\Seeders\NationalOrganizationSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
        Storage::fake('local');
        $this->seed(NationalOrganizationSeeder::class);
        $this->seed(RoleSeeder::class);
        $this->seed(LocalDemoSeeder::class);
        // Jumlah tagihan iuran bergantung tanggal, jadi yang diperiksa: seed kedua tidak menambah.
        $invoices = DB::table('invoices')->count();
        $this->seed(LocalDemoSeeder::class);

        $this->assertSame(10, MemberProfile::count());
        $this->assertSame(4, Organization::count());
        $this->assertSame(12, BoardAssignment::count());
        $this->assertSame($invoices, DB::table('invoices')->count());
        $this->assertSame(10, Role::count());
        $this->assertSame(2, DB::table('partners')->count());
        $this->assertSame(3, DB::table('org_documents')->count());
        $this->assertSame(1, DB::table('decisions')->count());
        $this->assertSame(['pendaftaran'], DB::table('elections')->pluck('status')->all());
        $this->assertSame(2, DB::table('candidates')->where('screening_status', 'lolos')->count());
        $this->assertSame('aktif', DB::table('partner_subscriptions')->orderBy('id')->value('status'));
    }
}
