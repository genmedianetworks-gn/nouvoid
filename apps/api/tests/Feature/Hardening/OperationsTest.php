<?php

namespace Tests\Feature\Hardening;

use App\Models\User;
use App\Modules\Identity\Actions\AccountCodes;
use App\Modules\Identity\Mail\AccountMail;
use App\Support\Ops\ErrorReporter;
use App\Support\Ops\Health;
use App\Support\Ops\ScheduledJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class OperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_setiap_pekerjaan_terjadwal_terdaftar_dan_tidak_bisa_tumpang_tindih(): void
    {
        Artisan::call('schedule:list');
        $events = app(Schedule::class)->events();

        $this->assertCount(count(ScheduledJobs::all()) + 1, $events);
        foreach ($events as $event) {
            if ($event->command !== null) {
                $this->assertTrue($event->withoutOverlapping, (string) $event->command);
            }
        }
    }

    public function test_semua_pekerjaan_bisa_dijalankan_dua_kali_dengan_aman(): void
    {
        $this->seed();
        $snapshot = fn () => [DB::table('ledger_entries')->count(), DB::table('invoices')->count(), DB::table('audit_logs')->count()];

        $this->artisan('ops:run-maintenance', ['--without-backup' => true])->assertSuccessful();
        $after = $snapshot();
        $this->travel(2)->days();
        $this->artisan('ops:run-maintenance', ['--without-backup' => true])->assertSuccessful();

        $this->assertSame($after, $snapshot());
    }

    public function test_pekerjaan_gagal_terlihat_lalu_pulih_setelah_diulang(): void
    {
        $this->app->bind(AccountCodes::class, fn () => throw new RuntimeException('sengaja'));
        $this->assertFalse(ScheduledJobs::run('accounts:prune-codes'));
        Artisan::call('ops:status');
        $this->assertStringContainsString('GAGAL', Artisan::output());

        $this->app->offsetUnset(AccountCodes::class);
        $this->travel(1)->seconds();
        $this->assertTrue(ScheduledJobs::run('accounts:prune-codes'));
        Artisan::call('ops:status');
        $this->assertMatchesRegularExpression('/accounts:prune-codes\s*\|\s*ok/', Artisan::output());
    }

    public function test_health_membaca_detak_scheduler(): void
    {
        config(['ops.require_scheduler' => true]);
        $this->assertSame('fail', app(Health::class)->check()['checks']['scheduler']);

        ScheduledJobs::mark(ScheduledJobs::HEARTBEAT, 'last_success_at');
        $this->assertTrue(app(Health::class)->check()['healthy']);

        $this->travel(6)->minutes();
        $this->assertFalse(app(Health::class)->check()['healthy']);
        config(['ops.require_scheduler' => false]);
        $this->assertTrue(app(Health::class)->check()['healthy']);
    }

    public function test_health_melaporkan_penyimpanan_dan_antrean_yang_bermasalah(): void
    {
        config(['filesystems.proofs_disk' => 'tidak-ada']);
        DB::table('failed_jobs')->insert(['uuid' => 'x', 'connection' => 'redis', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);

        $checks = app(Health::class)->check()['checks'];

        $this->assertSame('fail', $checks['storage']);
        $this->assertSame('fail', $checks['queue']);
        $this->assertSame('ok', $checks['database']);
    }

    public function test_email_kode_lewat_antrean_terenkripsi_dan_diulang(): void
    {
        $mail = new AccountMail('123456', 'register');

        $this->assertInstanceOf(ShouldQueue::class, $mail);
        $this->assertInstanceOf(ShouldBeEncrypted::class, $mail);
        $this->assertSame(3, $mail->tries);
    }

    public function test_laporan_error_tidak_membawa_data_pribadi_dan_mati_tanpa_dsn(): void
    {
        Http::fake();
        ErrorReporter::send(new RuntimeException('tanpa dsn'));
        Http::assertNothingSent();

        config(['ops.sentry_dsn' => 'https://kunci@o1.ingest.sentry.io/42']);
        ErrorReporter::send(new RuntimeException('gagal untuk budi@example.com nomor 081234567890'));
        try {
            DB::select('select * from tidak_ada where alamat = ?', ['Jalan Mawar 1']);
        } catch (\Throwable $e) {
            DB::rollBack();
            ErrorReporter::send($e);
        }

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://o1.ingest.sentry.io/api/42/envelope/'
            && ! str_contains($request->body(), 'budi@example.com') && ! str_contains($request->body(), '081234567890')
            && ! str_contains($request->body(), 'Mawar'));
    }

    public function test_retensi_menghapus_hanya_yang_sudah_lewat(): void
    {
        $buyer = User::factory()->create();
        $this->seed();
        $partner = DB::table('partners')->insertGetId(['owner_user_id' => $buyer->id, 'kind' => 'bengkel', 'business_name' => 'Uji', 'address' => 'uji',
            'regional_id' => DB::table('organizations')->min('id'), 'whatsapp' => '620000', 'status' => 'diajukan']);
        $old = fn (string $type, string $date) => DB::table('partner_events')->insert(['partner_id' => $partner, 'type' => $type, 'source' => 'langsung', 'occurred_on' => $date]);
        $old('lihat_profil', now()->subMonths(14)->toDateString());
        $old('lihat_profil', now()->subMonths(2)->toDateString());
        $old('klik_wa', now()->subMonths(14)->toDateString());

        $this->artisan('ops:prune-personal-data')->assertSuccessful();

        $this->assertSame(2, DB::table('partner_events')->count());
        $this->assertRejectedByDatabase('hanya bertambah', fn () => DB::table('partner_events')->delete());
    }
}
