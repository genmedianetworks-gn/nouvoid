<?php

namespace Tests\Feature\Commerce;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Data di-commit agar proses lain bisa membacanya, lalu database dibersihkan. */
class ConcurrencyTest extends ShopTestCase
{
    public function beginDatabaseTransaction(): void {}

    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        $this->artisan('migrate:fresh');
        parent::tearDown();
    }

    /**
     * Menahan satu baris sampai kedua proses menunggu kunci, lalu melepasnya.
     *
     * @return list<string>
     */
    private function race(Model $held, array $commands): array
    {
        config(['database.connections.holder' => config('database.connections.pgsql')]);
        $holder = DB::connection('holder');
        $holder->beginTransaction();
        $holder->select("select id from {$held->getTable()} where id = ? for update", [$held->getKey()]);

        $processes = array_map(function (array $arguments) {
            $process = new Process([PHP_BINARY, __DIR__.'/race.php', ...$arguments], base_path(), [
                'APP_ENV' => 'testing', 'DB_DATABASE' => config('database.connections.pgsql.database'),
            ], null, 60);
            $process->start();

            return $process;
        }, $commands);

        $deadline = microtime(true) + 30;
        do {
            usleep(100_000);
            $waiting = DB::scalar("select count(*) from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock'");
        } while ($waiting < count($commands) && microtime(true) < $deadline);
        $holder->rollBack();

        $output = array_map(function (Process $process) {
            $process->wait();

            return trim($process->getOutput().$process->getErrorOutput());
        }, $processes);
        $this->assertSame(count($commands), (int) $waiting, 'Kedua proses tidak sempat berebut: '.implode(' | ', $output));
        sort($output);

        return $output;
    }

    public function test_the_last_item_cannot_be_sold_twice(): void
    {
        [, $variant] = $this->product(variant: ['stock' => 1]);
        $buyers = User::factory()->count(2)->create();

        $results = $this->race($this->variant($variant), [
            ['order', (string) $buyers[0]->id, (string) $variant, (string) $this->rate],
            ['order', (string) $buyers[1]->id, (string) $variant, (string) $this->rate],
        ]);

        $this->assertSame(['ok', 'out_of_stock'], $results);
        $this->assertSame([1, 1], [$this->variant($variant)->stock, $this->variant($variant)->reserved]);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('invoices')->count());
    }

    public function test_one_draft_is_published_once(): void
    {
        $id = $this->post_($this->treasurer, "/organizations/{$this->chapterA->id}/org-reports",
            ['kind' => 'keuangan', 'period_start' => '2026-12-01', 'period_end' => '2026-12-22'])->assertCreated()->json('data.id');

        $results = $this->race($this->chapterA, [
            ['publish', (string) $this->treasurer->id, (string) $id],
            ['publish', (string) $this->treasurer->id, (string) $id],
        ]);

        $this->assertSame(['ok', 'report_published'], $results);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'report.published')->count());
    }
}
