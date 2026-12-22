<?php

namespace Tests\Feature\Finance;

use App\Models\User;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\LedgerReversal;
use Illuminate\Database\Eloquent\Model;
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
    private function race(Model $held, array $commands): array
    {
        config(['database.connections.holder' => config('database.connections.pgsql')]);
        $holder = DB::connection('holder');
        $holder->beginTransaction();
        $holder->select("select id from {$held->getTable()} where id = ? for update", [$held->getKey()]);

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
        $this->assertSame(1, DB::table('ledger_entries')->where('payment_id', $payment)->count());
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

    /** @return array{list<User>, list<Expense>} pengurus regional dan pengeluaran yang sudah disetujui */
    private function approvedExpenses(int ...$amounts): array
    {
        $head = $this->officer($this->west, 'ketua_regional');
        $treasurers = [$this->officer($this->west, 'bendahara_regional'), $this->officer($this->west, 'bendahara_regional')];
        $board = [$head, ...$treasurers];
        $expenses = [];
        foreach ($amounts as $i => $amount) {
            $this->actAs($head);
            $id = $this->postJson("/api/v1/organizations/{$this->west->id}/expenses", [
                'account_id' => DB::table('financial_accounts')->where('organization_id', $this->west->id)->where('status', 'aktif')->value('id'),
                'purpose' => 'operasional', 'category' => 'uji', 'amount' => $amount, 'recipient_name' => 'Penyedia Contoh',
                'description' => 'Uji rebutan.', 'is_beneficiary' => false,
            ], ['Idempotency-Key' => "rebut-{$i}"])->assertCreated()->json('data.id');
            foreach ($board as $voter) {
                $this->actAs($voter);
                $this->postJson("/api/v1/expenses/{$id}/votes", ['decision' => 'setuju']);
            }
            $expenses[] = Expense::query()->findOrFail($id);
        }

        return [$treasurers, $expenses];
    }

    public function test_paying_the_same_expense_twice_takes_the_money_once(): void
    {
        $this->openingBalance = 1_000_000;
        $this->setUpCash();
        [$treasurers, [$expense]] = $this->approvedExpenses(400_000);

        $results = $this->race($expense, [
            ['pay', (string) $treasurers[0]->id, (string) $expense->id],
            ['pay', (string) $treasurers[1]->id, (string) $expense->id],
        ]);

        $this->assertSame(['not_approved', 'ok'], $results);
        $this->assertSame(1, LedgerEntry::query()->count());
    }

    public function test_two_payments_cannot_overdraw_the_cash(): void
    {
        $this->openingBalance = 700_000;
        $this->setUpCash();
        [$treasurers, [$first, $second]] = $this->approvedExpenses(400_000, 400_000);
        $account = DB::table('financial_accounts')->where('id', $first->financial_account_id);

        $results = $this->race($first->account, [
            ['pay', (string) $treasurers[0]->id, (string) $first->id],
            ['pay', (string) $treasurers[1]->id, (string) $second->id],
        ]);

        $this->assertSame(['insufficient_balance', 'ok'], $results);
        $this->assertSame(400_000, (int) LedgerEntry::query()->sum('amount'));
    }

    public function test_one_entry_is_reversed_once_under_contention(): void
    {
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $this->openingBalance = 1_000_000;
        $this->setUpCash();
        $this->actAs($treasurer);
        $this->postJson("/api/v1/organizations/{$this->chapterA->id}/expenses", [
            'account_id' => DB::table('financial_accounts')->where('organization_id', $this->chapterA->id)->where('type', 'event')->value('id'),
            'purpose' => 'event', 'category' => 'uji', 'amount' => 100_000, 'recipient_name' => 'Penyedia Contoh',
            'description' => 'Uji rebutan.', 'is_beneficiary' => false,
        ], ['Idempotency-Key' => 'asal'])->assertCreated();
        $entry = LedgerEntry::query()->sole();

        $results = $this->race($this->chapterA, [
            ['reverse', (string) $treasurer->id, (string) $entry->id, 'satu'],
            ['reverse', (string) $treasurer->id, (string) $entry->id, 'dua'],
        ]);

        $this->assertSame(['already_reversed', 'ok'], $results);
        $this->assertSame(1, LedgerReversal::query()->count());
        $this->assertSame(2, LedgerEntry::query()->count());
    }

    public function test_a_late_vote_cannot_beat_the_deadline_resolution(): void
    {
        $board = array_map(fn () => $this->officer($this->west, 'bendahara_regional'), range(1, 4));
        $this->actAs($board[0]);
        $id = $this->postJson("/api/v1/organizations/{$this->west->id}/expenses", [
            'account_id' => DB::table('financial_accounts')->where('organization_id', $this->west->id)->where('status', 'aktif')->value('id'),
            'purpose' => 'operasional', 'category' => 'uji', 'amount' => 100_000, 'recipient_name' => 'Penyedia Contoh',
            'description' => 'Uji tenggat.', 'is_beneficiary' => false,
        ], ['Idempotency-Key' => 'tenggat'])->assertCreated()->json('data.id');
        foreach ([0, 1] as $i) {
            $this->actAs($board[$i]);
            $this->postJson("/api/v1/expenses/{$id}/votes", ['decision' => 'setuju'])->assertOk();
        }
        $expense = Expense::query()->findOrFail($id);

        // Proses anak berjalan sehari kemudian; penyelesaian dan suara terlambat berebut baris yang sama.
        $results = $this->race($expense, [
            ['resolve', (string) $board[0]->id, (string) $id, '2026-12-23 11:00:00'],
            ['vote', (string) $board[2]->id, (string) $id, '2026-12-23 11:00:00'],
        ]);

        $this->assertSame(['ok', 'voting_closed'], $results);
        $this->assertSame('ditolak', $expense->fresh()->status);
        $this->assertSame(0, DB::table('expense_approvals')->where('user_id', $board[2]->id)->where('source', 'aktif')->count());
    }

    /** Kas event dengan saldo awal untuk chapter A dan regional barat yang berisi. */
    private function setUpCash(): void
    {
        DB::table('financial_accounts')->whereIn('organization_id', [$this->west->id])->update(['status' => 'nonaktif']);
        $this->account($this->west);
        $this->account($this->chapterA, 'event');
    }
}
