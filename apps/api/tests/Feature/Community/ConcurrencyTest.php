<?php

namespace Tests\Feature\Community;

use App\Modules\Community\Models\Listing;
use App\Modules\Community\Models\Thread;
use App\Modules\Moderation\Models\ContentReport;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Proses kedua harus bisa membaca datanya, jadi data di-commit lalu database dibersihkan. */
class ConcurrencyTest extends CommunityTestCase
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
     * Menahan satu baris, menjalankan semua proses sampai menunggu kunci, lalu melepasnya.
     *
     * @return list<string>
     */
    private function race(Model $held, array $commands, ?callable $whileHeld = null): array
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
        $whileHeld && $whileHeld($holder);
        $holder->commit();

        $output = array_map(function (Process $process) {
            $process->wait();

            return trim($process->getOutput().$process->getErrorOutput());
        }, $processes);
        $this->assertSame(count($commands), (int) $waiting, 'Proses tidak sempat berebut: '.implode(' | ', $output));
        sort($output);

        return $output;
    }

    public function test_listing_cannot_be_sold_twice_at_once(): void
    {
        $seller = $this->writer();
        $id = $this->listing($seller);

        $results = $this->race(Listing::query()->findOrFail($id), [['sold', $seller->id, $id], ['sold', $seller->id, $id]]);

        $this->assertSame(['listing_not_active', 'ok'], $results);
    }

    public function test_reply_waiting_on_a_lock_is_refused(): void
    {
        $author = $this->writer();
        $id = $this->thread($author, $this->category());

        $results = $this->race(Thread::query()->findOrFail($id), [['reply', $author->id, $id]],
            fn ($holder) => $holder->update("update threads set status = 'dikunci', locked_at = now() where id = ?", [$id]));

        $this->assertSame(['thread_locked'], $results);
        $this->assertSame(0, DB::table('posts')->count());
    }

    public function test_two_reactions_at_once_leave_one(): void
    {
        $member = $this->writer();
        $id = $this->thread($this->writer(), $this->category());
        $memberProfile = $member->memberProfile;

        // Ditahan di baris thread lewat kunci kunci asing saat menyisipkan reaksi.
        $results = $this->race(Thread::query()->findOrFail($id), [['react', $member->id, $id], ['react', $member->id, $id]]);

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertSame(1, DB::table('reactions')->where('member_profile_id', $memberProfile->id)->count());
    }

    public function test_two_decisions_on_one_report_never_both_win(): void
    {
        $moderator = $this->moderator($this->chapterA);
        $national = $this->moderator($this->national, 'moderator_pusat');
        $thread = $this->thread($this->writer(), $this->category($this->chapterA));
        $report = $this->post_($this->writer(), '/reports', ['target_type' => 'thread', 'target_id' => $thread, 'reason' => 'spam'])->json('data.id');

        $results = $this->race(Thread::query()->findOrFail($thread), [
            ['resolve', $moderator->id, $report], ['resolve', $national->id, $report],
        ]);

        $this->assertSame(['ok', 'report_already_resolved'], $results);
        $this->assertSame('ditindak', ContentReport::query()->findOrFail($report)->status);
    }
}
