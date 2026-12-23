<?php

namespace Tests\Feature\Events;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Pembelian paket dan undian yang benar-benar bersamaan; data di-commit lalu database dibersihkan. */
class PackageConcurrencyTest extends PackageTestCase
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

    /** @return list<string> hasil kedua proses, diurutkan */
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

    public function test_the_last_shirt_is_sold_once_and_no_seat_stays_behind(): void
    {
        $package = $this->package(sizes: ['M' => 1]);
        [$a, $b] = [$this->buyer(), $this->buyer()];
        $buy = fn ($user) => ['package', $user->id, $package['event'], $package['type'], $package['item'], $package['variants']['M']];

        $this->assertSame(['ok', 'out_of_stock'], $this->race('events', $package['event'], [$buy($a), $buy($b)]));
        $this->assertSame([1, 1], $this->stockOf($package['variants']['M']));
        $this->assertSame(1, (int) DB::table('ticket_types')->value('seats_taken'));
        $this->assertSame(1, DB::table('invoices')->where('purpose', 'tiket_event')->count());
    }

    public function test_the_last_seat_is_sold_once_and_no_stock_stays_behind(): void
    {
        $package = $this->package(['quota' => 1]);
        [$a, $b] = [$this->buyer(), $this->buyer()];
        $buy = fn ($user) => ['package', $user->id, $package['event'], $package['type'], $package['item'], $package['variants']['M']];

        $this->assertSame(['ok', 'sold_out'], $this->race('events', $package['event'], [$buy($a), $buy($b)]));
        $this->assertSame([5, 1], $this->stockOf($package['variants']['M']));
    }

    public function test_a_package_and_a_shop_order_cannot_both_take_the_last_shirt(): void
    {
        $package = $this->package(sizes: ['M' => 1]);
        $this->account($this->chapterA, 'merchandise', 0);
        $rate = $this->post_($this->treasurer, "/organizations/{$this->chapterA->id}/shipping-rates", ['name' => 'Kurir', 'fee' => 0])->json('data.id');
        $variant = $package['variants']['M'];

        $this->assertSame(['ok', 'out_of_stock'], $this->race('product_variants', $variant, [
            ['package', $this->buyer()->id, $package['event'], $package['type'], $package['item'], $variant],
            ['order', $this->buyer()->id, $variant, $rate],
        ]));
        $this->assertSame([1, 1], $this->stockOf($variant));
    }

    public function test_one_unit_is_drawn_once_and_one_person_wins_once(): void
    {
        $event = $this->openEvent();
        $registration = $this->rsvp($event, '081200000099', 'Peserta Tunggal')->json('data.id');
        $this->move($event, 'start');
        $this->checkIn($event, ['registration_id' => $registration])->assertOk();
        [$first, $second] = array_map(fn (string $name) => $this->post_($this->head, "/events/{$event}/prizes", [
            'name' => $name, 'quantity' => 1, 'source' => 'sumbangan', 'draw_method' => 'aplikasi',
        ])->assertCreated()->json('data.id'), ['Helm', 'Jaket']);

        $this->assertSame(['no_eligible_participant', 'ok'], $this->race('events', $event, [
            ['draw', $this->head->id, $first], ['draw', $this->head->id, $second],
        ]));
        $this->assertSame(1, DB::table('prize_draws')->count());

        $drawn = DB::table('prize_draws')->value('prize_id');
        $this->assertSame(['prize_exhausted', 'prize_exhausted'], $this->race('events', $event, [
            ['draw', $this->head->id, $drawn], ['draw', $this->head->id, $drawn],
        ]));
    }
}
