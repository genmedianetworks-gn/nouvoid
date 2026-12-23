<?php

namespace Tests\Feature\Events;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Data di-commit agar proses kedua bisa membacanya, lalu database dibersihkan. */
class ConcurrencyTest extends EventTestCase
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
     * Menahan baris event sampai kedua proses menunggu kuncinya, lalu melepasnya.
     *
     * @return list<string>
     */
    private function race(int $event, array $commands): array
    {
        config(['database.connections.holder' => config('database.connections.pgsql')]);
        $holder = DB::connection('holder');
        $holder->beginTransaction();
        $holder->select('select id from events where id = ? for update', [$event]);

        $processes = array_map(function (array $arguments) {
            $process = new Process([PHP_BINARY, __DIR__.'/race.php', ...array_map('strval', $arguments)], base_path(), [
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

        $results = array_map(function (Process $process) {
            $process->wait();

            return trim($process->getOutput().$process->getErrorOutput());
        }, $processes);
        sort($results);

        return $results;
    }

    public function test_the_last_seat_is_taken_once(): void
    {
        $event = $this->event(['quota' => 1]);
        $this->move($event, 'open');

        $this->assertSame(['event_full', 'ok'], $this->race($event, [
            ['rsvp', $this->head->id, $event, '081200000001'], ['rsvp', $this->head->id, $event, '081200000002'],
        ]));
        $this->assertSame(1, DB::table('event_registrations')->count());
    }

    public function test_one_phone_registers_once(): void
    {
        $event = $this->event();
        $this->move($event, 'open');

        $this->assertSame(['already_registered', 'ok'], $this->race($event, [
            ['rsvp', $this->head->id, $event, '081200000001'], ['rsvp', $this->head->id, $event, '081200000001'],
        ]));
    }

    public function test_two_check_ins_count_once(): void
    {
        $event = $this->event();
        $this->move($event, 'open');
        $id = $this->rsvp($event)->json('data.id');
        $this->move($event, 'start');

        $this->assertSame(['already', 'ok'], $this->race($event, [
            ['checkin', $this->head->id, $event, $id], ['checkin', $this->head->id, $event, $id],
        ]));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'registration.checked_in')->count());
    }

    public function test_a_cancelled_event_never_keeps_a_seat(): void
    {
        $event = $this->event();
        $this->move($event, 'open');

        $results = $this->race($event, [['cancel', $this->head->id, $event], ['rsvp', $this->head->id, $event, '081200000001']]);

        $this->assertContains('ok', $results);
        $this->assertSame(0, DB::table('event_registrations')->where('status', '!=', 'batal')->count());
        $this->assertSame(0, DB::table('events')->where('id', $event)->value('seats_taken'));
    }

    public function test_a_report_publishes_once(): void
    {
        $event = $this->running();
        $this->move($event, 'finish');
        $report = $this->draftReport($event)->json('data.id');

        $this->assertSame(['ok', 'report_published'], $this->race($event, [
            ['publish', $this->treasurer->id, $report], ['publish', $this->treasurer->id, $report],
        ]));
    }
}
