<?php

namespace Tests\Feature\Dues;

use App\Modules\Finance\Dues\Models\OrgSubscription;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\LedgerEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Proses kedua harus bisa membaca datanya, jadi data di-commit lalu database dibersihkan. */
class DuesConcurrencyTest extends DuesTestCase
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

    /** Menahan satu baris sampai semua proses menunggu kunci, lalu melepasnya. */
    private function race(Model $held, array $commands): array
    {
        config(['database.connections.holder' => config('database.connections.pgsql')]);
        $holder = DB::connection('holder');
        $holder->beginTransaction();
        $holder->select("select id from {$held->getTable()} where id = ? for update", [$held->getKey()]);

        $processes = array_map(function (array $arguments) {
            $process = new Process([PHP_BINARY, __DIR__.'/race.php', ...array_map(strval(...), $arguments)], base_path(), [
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
        $this->assertSame(count($commands), (int) $waiting, 'Proses tidak sempat berebut: '.implode(' | ', $output));
        sort($output);

        return $output;
    }

    public function test_two_generators_at_once_create_one_bill_per_chapter(): void
    {
        $run = ['generate', '2026-12-22 10:00:00', 0, 'chapter'];
        $this->assertSame(['ok', 'ok'], $this->race($this->chapterA, [$run, $run]));

        $this->assertSame(3, OrgSubscription::query()->count());
        $this->assertSame(3, Invoice::query()->where('purpose', 'iuran_tahunan_chapter')->count());
    }

    public function test_two_renewal_requests_at_once_leave_one_open_bill(): void
    {
        $member = $this->privater();
        $results = $this->race($member, [
            ['renew', '2026-12-22 10:00:00', $member->user_id, 'satu'],
            ['renew', '2026-12-22 10:00:00', $member->user_id, 'dua'],
        ]);

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertSame(1, Invoice::query()->where('payer_member_profile_id', $member->id)->count());
    }

    public function test_proof_in_time_survives_an_evaluation_running_at_the_same_moment(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $this->generate('chapter');
        $due = $this->subscription($this->chapterA);
        $this->at('2027-01-31 23:59:59');
        $this->upload($head, $due->invoice_id);

        $this->assertSame(['ok', 'ok'], $this->race($due->invoice, [
            ['evaluate', '2027-02-01 00:00:05', 0, '-'],
            ['evaluate', '2027-02-01 00:00:05', 0, '-'],
        ]));
        $this->assertSame('belum_bayar', $due->fresh()->status);
        $this->assertSame('aktif', $this->chapterA->fresh()->status->value);
    }

    public function test_two_verifications_at_once_restore_and_post_once(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $treasurer = $this->officer($this->west, 'bendahara_regional');
        $this->generate('chapter');
        $due = $this->subscription($this->chapterA);
        $this->at('2027-02-02 09:00:00');
        $this->evaluate();
        $payment = $this->upload($head, $due->invoice_id);

        $run = ['verify', '2027-02-02 10:00:00', $treasurer->id, $payment];
        $this->assertSame(['ok', 'payment_already_processed'], $this->race($due->invoice, [$run, $run]));
        $this->assertSame(1, LedgerEntry::query()->where('payment_id', $payment)->count());
        $this->assertSame('aktif', $this->chapterA->fresh()->status->value);
    }
}
