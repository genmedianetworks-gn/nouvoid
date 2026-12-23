<?php

namespace Tests\Feature\Events;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Rollback dan migrasi ulang Stage 7B, di dalam transaksi uji yang dibatalkan sesudahnya. */
class PackageMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_stage_7b_migrations_roll_back_and_run_again(): void
    {
        $migrations = array_map(fn (string $name) => require database_path("migrations/{$name}.php"), [
            '2026_12_23_950001_create_ticket_packages',
            '2026_12_23_950002_split_package_ledger',
            '2026_12_23_950003_create_doorprize',
        ]);

        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }
        $this->assertFalse(Schema::hasTable('event_prizes'));
        $this->assertFalse(Schema::hasColumn('event_registrations', 'goods_status'));
        $this->assertStringNotContainsString('merchandise', DB::scalar("select pg_get_functiondef('ledger_entries_check_insert'::regproc)"));

        foreach ($migrations as $migration) {
            $migration->up();
        }
        $this->assertTrue(Schema::hasTable('prize_draws'));
        $this->assertStringContainsString("origin.category <> 'merchandise'", DB::scalar("select pg_get_functiondef('ledger_entries_check_insert'::regproc)"));
    }
}
