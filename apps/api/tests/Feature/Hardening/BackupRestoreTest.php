<?php

namespace Tests\Feature\Hardening;

use App\Models\User;
use App\Support\Ops\Backup;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Tanpa transaksi pembungkus: pg_dump hanya melihat data yang sudah di-commit. */
class BackupRestoreTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/uji-cadangan-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->folder);
        config(['ops.backup.directory' => $this->folder, 'ops.backup.key' => bin2hex(random_bytes(32)),
            'filesystems.disks.uji' => ['driver' => 'local', 'root' => "{$this->folder}-berkas", 'throw' => true],
            'filesystems.proofs_disk' => 'uji', 'filesystems.documents_disk' => 'uji', 'filesystems.media_disk' => 'uji']);
        $this->artisan('migrate:fresh', ['--seed' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        File::deleteDirectory("{$this->folder}-berkas");
        // Tes berikutnya mulai dari database bersih.
        RefreshDatabaseState::$migrated = false;
        $this->artisan('migrate:fresh');
        parent::tearDown();
    }

    public function test_cadangan_terenkripsi_bisa_dipulihkan_ke_database_terpisah(): void
    {
        User::factory()->create(['email' => 'cadangan@example.test']);
        Storage::disk('uji')->put('payment-proofs/2026/12/bukti.png', 'isi-bukti-rahasia');

        $this->artisan('ops:backup')->assertSuccessful();
        $folder = app(Backup::class)->folders()[0];

        $this->assertStringNotContainsString('cadangan@example.test', File::get("{$folder}/database.dump.enc"));
        $this->assertStringNotContainsString('isi-bukti-rahasia', File::get("{$folder}/files.tar.enc"));
        $this->assertStringNotContainsString('cadangan@example.test', File::get("{$folder}/manifest.json"));
        // Data yang berubah sesudah cadangan tidak memengaruhi uji pulih.
        User::factory()->create();
        $report = app(Backup::class)->restoreCheck(null, 'nouvoid_restore_uji', false);

        $this->assertTrue($report['ok'], json_encode($report['rows']));
        $this->assertNull(DB::selectOne("select 1 from pg_database where datname = 'nouvoid_restore_uji'"));
    }

    public function test_cadangan_rusak_atau_kunci_salah_ditolak(): void
    {
        $this->artisan('ops:backup')->assertSuccessful();
        config(['ops.backup.key' => str_repeat('0', 64)]);

        $this->artisan('ops:restore-check', ['--database' => 'nouvoid_restore_uji'])->assertFailed();
    }

    public function test_tanpa_tujuan_cadangan_perintah_gagal_dan_terlihat(): void
    {
        config(['ops.backup.directory' => null]);

        $this->artisan('ops:backup')->assertFailed();
        $this->artisan('ops:restore-check', ['--database' => DB::connection()->getDatabaseName()])->assertFailed();
    }

    public function test_hanya_cadangan_terbaru_per_periode_yang_disimpan(): void
    {
        foreach (range(0, 399, 3) as $daysAgo) {
            $name = "{$this->folder}/nouvoid-".now()->subDays($daysAgo)->utc()->format('Ymd-His');
            File::ensureDirectoryExists($name);
            File::put("{$name}/manifest.json", '{}');
        }
        File::ensureDirectoryExists("{$this->folder}/folder-lain");

        app(Backup::class)->prune();
        $left = count(app(Backup::class)->folders());

        $this->assertGreaterThanOrEqual(7, $left);
        $this->assertLessThanOrEqual(17, $left);
        $this->assertDirectoryExists("{$this->folder}/folder-lain");
    }
}
