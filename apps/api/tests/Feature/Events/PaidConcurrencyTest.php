<?php

namespace Tests\Feature\Events;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Dua proses sungguhan berebut; data di-commit lalu database dibersihkan. */
class PaidConcurrencyTest extends PaidTestCase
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
    private function race(string $table, int $id, array $commands): array
    {
        config(['database.connections.holder' => config('database.connections.pgsql')]);
        $holder = DB::connection('holder');
        $holder->beginTransaction();
        $holder->select("select id from {$table} where id = ? for update", [$id]);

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

    public function test_the_last_ticket_is_sold_once(): void
    {
        $event = $this->approvedPaidEvent();
        $type = $this->ticketType($event, ['quota' => 1]);
        [$a, $b] = [$this->buyer(), $this->buyer()];

        $this->assertSame(['ok', 'sold_out'], $this->race('events', $event, [
            ['buy', $a->id, $event, $type], ['buy', $b->id, $event, $type],
        ]));
        $this->assertSame(1, DB::table('event_registrations')->count());
        $this->assertSame(1, DB::table('invoices')->where('purpose', 'tiket_event')->count());
    }

    public function test_the_last_tier_slot_is_agreed_once(): void
    {
        $event = $this->openEvent();
        $tier = $this->tier($event, ['quota' => 1]);
        $first = $this->record($event, $tier)->json('data.id');
        $second = $this->record($event, $tier, ['sponsor_name' => 'CV Kedua'])->json('data.id');

        $this->assertSame(['ok', 'tier_full'], $this->race('sponsorship_tiers', $tier, [
            ['agree', $this->head->id, $first], ['agree', $this->head->id, $second],
        ]));
        $this->assertSame(1, (int) DB::table('sponsorship_tiers')->value('slots_taken'));
    }

    public function test_one_payment_is_posted_once(): void
    {
        $event = $this->openEvent();
        [, $invoice] = $this->billed($event, $this->tier($event));
        $payment = $this->pay($this->treasurer, $invoice, [], $this->image())->json('data.id');

        $results = $this->race('invoices', $invoice->id, [
            ['verify', $this->head->id, $payment], ['verify', $this->head->id, $payment],
        ]);
        $this->assertContains('ok', $results);
        $this->assertSame(1, DB::table('ledger_entries')->where('payment_id', $payment)->count());
        $this->assertSame(500_000, (int) DB::table('sponsorships')->value('received_amount'));
    }

    public function test_the_surplus_is_moved_once(): void
    {
        $event = $this->openEvent();
        [, $invoice] = $this->billed($event, $this->tier($event));
        $payment = $this->pay($this->treasurer, $invoice, [], $this->image())->json('data.id');
        $this->verify($this->head, $payment)->assertOk();
        $this->move($event, 'start', 'finish');
        $this->publish($this->draftReport($event)->json('data.id'))->assertOk();

        $this->assertSame(['nothing_to_transfer', 'ok'], $this->race('events', $event, [
            ['surplus', $this->treasurer->id, $event], ['surplus', $this->treasurer->id, $event],
        ]));
        $this->assertSame(1, DB::table('event_surplus_transfers')->count());
    }
}
