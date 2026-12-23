<?php

namespace Tests\Feature\Elections;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Data di-commit agar proses lain bisa membacanya, lalu database dibersihkan. */
class ConcurrencyTest extends ElectionTestCase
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
     * Menahan baris pemilihan sampai kedua proses menunggu kunci, lalu melepasnya.
     * Tiap perintah diawali jam prosesnya.
     *
     * @return list<string>
     */
    private function race(int $election, array $commands): array
    {
        config(['database.connections.holder' => config('database.connections.pgsql')]);
        $holder = DB::connection('holder');
        $holder->beginTransaction();
        $holder->select('select id from elections where id = ? for update', [$election]);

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

        $output = array_map(function (Process $process) {
            $process->wait();

            return trim($process->getOutput().$process->getErrorOutput());
        }, $processes);
        $this->assertSame(count($commands), (int) $waiting, 'Kedua proses tidak sempat berebut: '.implode(' | ', $output));
        sort($output);

        return $output;
    }

    /** @return array{int, int, int, int} pemilihan, calon pertama, calon kedua, jabatan */
    private function votingElection(): array
    {
        $election = $this->registrationElection($this->west);
        $first = $this->candidate($election, $this->west);
        $second = $this->candidate($election, $this->west);
        $this->startVoting($election, $this->west);

        return [$election, $first, $second, $this->headPosition($this->west)->id];
    }

    public function test_one_chapter_cannot_vote_twice_at_the_same_moment(): void
    {
        [$election, $first, $second, $position] = $this->votingElection();

        $now = '2026-12-28T09:00:00+07:00';
        $results = $this->race($election, [
            [$now, 'vote', $this->headA->id, $election, $position, $first],
            [$now, 'vote', $this->headA->id, $election, $position, $second],
        ]);

        $this->assertSame(['already_voted', 'ok'], $results);
        $this->assertSame(1, DB::table('votes')->count());
    }

    public function test_a_vote_racing_the_close_is_either_counted_or_refused(): void
    {
        [$election, $first, , $position] = $this->votingElection();

        // Jam suara masih sebelum batas, jam penutupan sesudahnya.
        $results = $this->race($election, [
            ['2026-12-29T16:59:59+07:00', 'vote', $this->headA->id, $election, $position, $first],
            ['2026-12-29T17:00:01+07:00', 'close', $this->committees[$this->west->id]['ketua']->id, $election],
        ]);

        $this->assertContains($results, [['ok', 'ok'], ['ok', 'voting_closed']]);
        $counted = DB::table('votes')->count();
        $this->assertSame($results === ['ok', 'ok'] ? 1 : 0, $counted);
        $this->assertSame('selesai', DB::table('elections')->where('id', $election)->value('status'));
        // Hitungan penutupan sama dengan suara yang tersimpan: tidak ada suara menyusul.
        $this->assertSame($counted === 1 ? 'ditetapkan' : 'menunggu_mufakat',
            DB::table('election_positions')->where('election_id', $election)->value('state'));
    }

    public function test_the_voter_list_is_frozen_once(): void
    {
        $election = $this->registrationElection($this->west);
        $this->candidate($election, $this->west);
        $this->handover($election, $this->west)->assertCreated();
        $chair = $this->committees[$this->west->id]['ketua']->id;
        $now = '2026-12-28T09:00:00+07:00';

        $results = $this->race($election, [[$now, 'open', $chair, $election], [$now, 'open', $chair, $election]]);

        $this->assertSame(['invalid_transition', 'ok'], $results);
        $this->assertSame(2, DB::table('election_voters')->count());
    }

    public function test_one_election_is_ratified_once(): void
    {
        [$election] = $this->finalizedElection($this->west);
        $chair = $this->committees[$this->west->id]['ketua']->id;
        $now = '2027-01-02T09:00:00+07:00';

        $results = $this->race($election, [[$now, 'ratify', $chair, $election], [$now, 'ratify', $chair, $election]]);

        $this->assertSame(['invalid_transition', 'ok'], $results);
        $this->assertSame(1, DB::table('board_assignments')->where('election_id', $election)->count());
    }
}
