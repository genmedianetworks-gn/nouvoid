<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Proses kedua harus bisa membaca datanya, jadi data di sini di-commit
 * (tanpa transaksi pembungkus) lalu database dibersihkan.
 */
class ConcurrencyTest extends FinanceTestCase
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
     * Menahan baris invoice, menjalankan dua proses sampai keduanya menunggu kunci itu,
     * lalu melepasnya, sehingga keduanya benar-benar berebut.
     *
     * @return list<string>
     */
    private function race(Invoice $invoice, array $commands): array
    {
        config(['database.connections.holder' => config('database.connections.pgsql')]);
        $holder = DB::connection('holder');
        $holder->beginTransaction();
        $holder->select('select id from invoices where id = ? for update', [$invoice->id]);

        $processes = array_map(function (array $arguments) {
            $process = new Process([PHP_BINARY, __DIR__.'/race.php', ...$arguments], base_path(), [
                'APP_ENV' => 'testing', 'DB_DATABASE' => config('database.connections.pgsql.database'),
                'FINANCE_PROOF_ROOT' => config('filesystems.disks.local.root'),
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

    public function test_two_simultaneous_verifications_succeed_only_once(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $payment = $this->pay($member->user, $invoice)->assertCreated()->json('data.id');

        $results = $this->race($invoice, [
            ['verify', (string) $treasurer->id, (string) $payment],
            ['verify', (string) $head->id, (string) $payment],
        ]);

        $this->assertSame(['ok', 'payment_already_processed'], $results);
        $this->assertSame(50_000, $invoice->fresh()->paid_amount);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'payment.verified')->count());
    }

    public function test_two_simultaneous_uploads_leave_one_pending_payment(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);
        $files = [];
        foreach ([1, 2] as $shade) {
            $files[$shade] = tempnam(sys_get_temp_dir(), 'bukti');
            file_put_contents($files[$shade], $this->proof($shade)->getContent());
        }

        $results = $this->race($invoice, [
            ['submit', (string) $member->user_id, (string) $invoice->id, $files[1]],
            ['submit', (string) $member->user_id, (string) $invoice->id, $files[2]],
        ]);
        array_map('unlink', $files);

        $this->assertSame(['ok', 'payment_pending_exists'], $results);
        $this->assertSame(1, DB::table('payments')->count());
    }
}
