<?php

namespace Tests\Feature\Hardening;

use App\Models\User;
use App\Modules\Governance\Models\AuditLog;
use App\Support\Logging\Redactor;
use App\Support\ProductionGuard;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class LeakageTest extends TestCase
{
    use RefreshDatabase;

    public function test_log_tidak_memuat_kata_sandi_kode_token_rekening_atau_alamat(): void
    {
        $path = storage_path('logs/redaksi-test.log');
        File::delete($path);
        config(['logging.channels.redaksi' => ['driver' => 'single', 'path' => $path, 'tap' => [Redactor::class]]]);

        Log::channel('redaksi')->error('Kode pendaftaran akun: 482913 untuk budi@example.com, Bearer 12|abcdefghijklmnopqrstuvwxyz0123456789ABCD rek 1234567890123', [
            'password' => 'rahasia-sekali',
            'input' => ['address' => 'Jalan Melati 5', 'phone' => '081234567890', 'code' => '482913'],
        ]);
        try {
            DB::select('select * from tabel_tidak_ada where alamat = ?', ['Jalan Kenanga 9']);
        } catch (QueryException $e) {
            Log::channel('redaksi')->error('query gagal', ['exception' => $e]);
        }
        $written = File::get($path);
        File::delete($path);

        foreach (['482913', 'budi@example.com', 'abcdefghijklmnop', '1234567890123', 'rahasia-sekali', 'Melati', '081234567890', 'Kenanga'] as $secret) {
            $this->assertStringNotContainsString($secret, $written);
        }
        $this->assertStringContainsString('tabel_tidak_ada', $written);
    }

    public function test_isi_email_mode_log_tidak_masuk_log_aplikasi(): void
    {
        $this->assertSame('mail', config('mail.mailers.log.channel'));
        $this->assertStringEndsWith('mail.log', config('logging.channels.mail.path'));
    }

    public function test_audit_menyamarkan_rekening_email_sponsor_dan_nama_donatur(): void
    {
        $user = User::factory()->create();
        AuditLog::record($user, 'uji', $user, null, [
            'account_number' => '9876543210', 'sponsor_email' => 'sponsor@contoh.id',
            'nested' => ['donor_name' => 'Siti Aminah'],
        ]);

        $before = AuditLog::query()->latest('id')->first()->before;

        $this->assertSame('****3210', $before['account_number']);
        $this->assertSame('s***@contoh.id', $before['sponsor_email']);
        $this->assertSame('Siti A.', $before['nested']['donor_name']);
    }

    public function test_jawaban_api_membawa_header_keamanan_dan_id_permintaan(): void
    {
        $this->getJson('/api/v1/health')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'")
            ->assertHeader('X-Request-Id');
    }

    public function test_error_tak_terduga_tidak_membocorkan_rincian(): void
    {
        config(['app.debug' => false]);
        Route::middleware('api')->get('/api/v1/uji-meledak', fn () => throw new RuntimeException('rahasia internal'));

        $response = $this->getJson('/api/v1/uji-meledak')->assertStatus(500)->assertJsonPath('code', 'server_error');

        $this->assertStringNotContainsString('rahasia', $response->getContent());
    }

    public function test_cors_hanya_origin_yang_didaftarkan(): void
    {
        $this->assertNotContains('*', config('cors.allowed_origins'));
        $this->getJson('/api/v1/health', ['Origin' => 'https://jahat.example'])
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
    }

    public function test_produksi_menolak_debug_dan_email_ke_log(): void
    {
        ProductionGuard::check('local', true, 'log');
        ProductionGuard::check('production', false, 'smtp');

        foreach ([[true, 'smtp'], [false, 'log'], [false, 'array']] as [$debug, $mailer]) {
            try {
                ProductionGuard::check('production', $debug, $mailer);
                $this->fail('Setelan tidak aman diterima.');
            } catch (RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
