<?php

namespace Tests\Feature\Hardening;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Organization\Models\Organization;
use Database\Seeders\NationalOrganizationSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** C01: pada database kosong, chapter pendiri memberi ketua regional agar pendaftaran chapter bisa berjalan. */
class LoadFoundersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([NationalOrganizationSeeder::class, RoleSeeder::class]);
        $this->admin = User::factory()->create();
        SystemAdmin::query()->create(['user_id' => $this->admin->id, 'granted_at' => now()]);
        $this->file = tempnam(sys_get_temp_dir(), 'awal');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_check_mode_saves_nothing(): void
    {
        $this->write($this->payload());

        $this->artisan($this->command().' --check')->assertSuccessful();

        $this->assertSame(1, Organization::query()->count());
        $this->assertSame(1, User::query()->count());
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_founders_hold_office_without_any_bill_and_it_runs_only_once(): void
    {
        $this->write($this->payload());

        $this->artisan($this->command())->assertSuccessful();

        $regional = Organization::query()->where('name', 'Regional Uji')->firstOrFail();
        $head = User::findByEmail('ketuareg@example.org');
        $this->assertTrue(app(EffectivePermissions::class)->allows($head, Permission::ScreenChapterRegistrations, $regional));
        $this->assertSame(6, BoardAssignment::query()->where('status', 'aktif')->count());
        $this->assertSame(0, DB::table('invoices')->count());
        $this->assertGreaterThan(0, AuditLog::query()->where('action', 'member.created_by_setup')->count());

        $this->artisan($this->command())->assertFailed();
    }

    public function test_a_bad_file_or_a_stranger_as_national_officer_changes_nothing(): void
    {
        $payload = $this->payload();
        $payload['national']['head']['email'] = 'orangluar@example.org';
        $this->write($payload);
        $this->artisan($this->command())->assertFailed();

        unset($payload['regionals'][0]['chapter']['head']['email']);
        $this->write($payload);
        $this->artisan($this->command())->assertFailed();

        $this->assertSame(1, Organization::query()->count());
        $this->assertSame(1, User::query()->count());
    }

    private function command(): string
    {
        // Garis miring terbalik Windows dibaca sebagai escape oleh pengurai perintah.
        $file = str_replace('\\', '/', $this->file);

        return "ops:load-founders {$file} --by={$this->admin->email}";
    }

    private function write(array $payload): void
    {
        file_put_contents($this->file, json_encode($payload));
    }

    private function payload(): array
    {
        $person = fn (string $key) => ['name' => "Orang {$key}", 'email' => "{$key}@example.org", 'city' => 'Kota Uji'];

        return [
            'term' => ['name' => 'Periode awal', 'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addYears(2)->toDateString()],
            'national' => ['head' => $person('ketuareg'), 'treasurer' => $person('bendahara')],
            'regionals' => [[
                'name' => 'Regional Uji', 'region' => 'Barat', 'head' => $person('ketuareg'), 'treasurer' => $person('bendaharareg'),
                'chapter' => ['name' => 'Chapter Uji', 'region' => 'Barat', 'head' => $person('ketua'), 'treasurer' => $person('bendahara')],
            ]],
        ];
    }
}
