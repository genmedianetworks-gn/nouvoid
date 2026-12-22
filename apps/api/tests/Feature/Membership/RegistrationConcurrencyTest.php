<?php

namespace Tests\Feature\Membership;

use App\Modules\Finance\Models\Invoice;
use App\Modules\Membership\Models\ChapterRegistration;
use App\Modules\Membership\Models\MemberRegistration;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Proses kedua harus bisa membaca datanya, jadi data di-commit lalu database dibersihkan. */
class RegistrationConcurrencyTest extends RegistrationTestCase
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

    public function test_two_simultaneous_approvals_create_one_profile(): void
    {
        $user = $this->applicant();
        $head = $this->officer($this->chapterB, 'ketua_chapter');
        $treasurer = $this->officer($this->chapterB, 'bendahara_chapter');
        $id = $this->applyMember($user, $this->chapterB)->assertCreated()->json('data.id');

        $results = $this->race(MemberRegistration::query()->findOrFail($id), [
            ['approve', $head->id, $id],
            ['approve', $treasurer->id, $id],
        ]);

        $this->assertSame(['ok', 'registration_not_reviewable'], $results);
        $this->assertSame(1, DB::table('member_profiles')->where('user_id', $user->id)->count());
    }

    public function test_simultaneous_approvals_never_share_a_member_number(): void
    {
        $head = $this->officer($this->chapterB, 'ketua_chapter');
        $ids = array_map(fn () => $this->applyMember($this->applicant(), $this->chapterB)->json('data.id'), range(1, 4));

        // Semua berhenti di baris chapter tujuan saat hendak mencatat keanggotaan.
        $results = $this->race($this->chapterB, array_map(fn (int $id) => ['approve', $head->id, $id], $ids));

        $this->assertSame(['ok', 'ok', 'ok', 'ok'], $results);
        $this->assertSame(4, DB::table('member_profiles')->where('member_number', 'like', 'NVI-%')->distinct()->count('member_number'));
    }

    public function test_two_simultaneous_applications_leave_one_open(): void
    {
        $user = $this->applicant();

        $results = $this->race($user, [
            ['apply', $user->id, $this->chapterB->id, 'satu'],
            ['apply', $user->id, $this->chapterB->id, 'dua'],
        ]);

        $this->assertSame(['ok', 'registration_open'], $results);
        $this->assertSame(1, DB::table('member_registrations')->count());
    }

    public function test_rejection_and_verification_never_both_win(): void
    {
        $user = $this->applicant();
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $response = $this->applyMember($user, $this->chapterA)->assertCreated();
        $invoice = Invoice::query()->findOrFail($response->json('data.invoice.id'));
        $payment = $this->pay($user, $invoice)->assertCreated()->json('data.id');

        $results = $this->race($invoice, [
            ['reject', $head->id, $response->json('data.id')],
            ['verify', $treasurer->id, $payment],
        ]);

        $this->assertSame(['ok', 'payment_in_progress'], $results);
        $this->assertSame('menunggu_bayar', DB::table('member_registrations')->value('status'));
    }

    public function test_two_simultaneous_endorsements_create_one_chapter(): void
    {
        $regionalHead = $this->officer($this->west, 'ketua_regional');
        $treasurer = $this->officer($this->west, 'bendahara_regional');
        $heads = [$this->officer($this->national, 'ketua_pusat')];
        $user = $this->applicant();
        $id = $this->applyChapter($user)->assertCreated()->json('data.id');
        $this->send($regionalHead, "/chapter-registrations/{$id}/screen", ['decision' => 'setuju'])->assertOk();
        $invoice = $this->send($heads[0], "/chapter-registrations/{$id}/moderate", ['decision' => 'setuju'])->json('data.invoice.id');
        $this->settle($user, $invoice, $treasurer);

        $results = $this->race(ChapterRegistration::query()->findOrFail($id), [
            ['endorse', $heads[0]->id, $id],
            ['endorse', $heads[0]->id, $id],
        ]);

        $this->assertSame(['ok', 'registration_not_reviewable'], $results);
        $this->assertSame(1, DB::table('organizations')->where('name', 'Chapter Baru')->count());
    }
}
