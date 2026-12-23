<?php

namespace Tests\Feature\Hardening;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** scripts/db-runtime-role.sql dijalankan di dalam transaksi test, jadi tidak meninggalkan akun. */
class DatabaseRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_akun_aplikasi_tidak_bisa_mematikan_penjaga_buku_kas(): void
    {
        if (! DB::selectOne('select rolsuper or rolcreaterole as ok from pg_roles where rolname = current_user')->ok) {
            $this->markTestSkipped('Akun database test tidak boleh membuat role.');
        }
        DB::unprepared(file_get_contents(base_path('../../scripts/db-runtime-role.sql')));
        DB::statement('set local role nouvoid_app');

        DB::table('audit_logs')->count();
        $this->assertRejectedByDatabase('must be owner', fn () => DB::statement('alter table ledger_entries disable trigger user'));
        $this->assertRejectedByDatabase('permission denied', fn () => DB::statement('delete from ledger_entries'));
        $this->assertRejectedByDatabase('permission denied', fn () => DB::statement("update audit_logs set action = 'x'"));

        DB::statement('reset role');
    }
}
