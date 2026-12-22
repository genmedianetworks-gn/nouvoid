<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;

class ExpensePaymentTest extends CashTestCase
{
    private function approved(array $board, int $amount = 500_000, array $data = []): int
    {
        $expense = $this->submit($board[2], $this->west, $amount, $data)->assertCreated()->json('data.id');
        foreach ($board as $voter) {
            $this->vote($voter, $expense);
        }
        $this->assertSame('disetujui', $this->statusOf('expenses', $expense));

        return $expense;
    }

    public function test_balance_drops_only_when_an_approved_expense_is_paid(): void
    {
        $board = $this->board($this->west, 3);
        $expense = $this->submit($board[2], $this->west, 500_000)->json('data.id');
        $this->assertSame(5_000_000, $this->balance($this->west));
        $this->payExpense($board[1], $expense)->assertStatus(409)->assertJsonPath('code', 'not_approved');

        foreach ($board as $voter) {
            $this->vote($voter, $expense);
        }
        $this->assertSame(5_000_000, $this->balance($this->west));

        $this->payExpense($board[0], $expense)->assertForbidden();
        $this->payExpense($board[1], $expense)->assertOk()->assertJsonPath('data.status', 'tercatat');
        $this->payExpense($board[1], $expense)->assertStatus(409);

        $this->assertSame(4_500_000, $this->balance($this->west));
        $entry = LedgerEntry::query()->sole();
        $this->assertSame(['keluar', 'pengeluaran', $expense], [$entry->direction, $entry->kind, $entry->expense_id]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'expense.paid')->count());
    }

    public function test_payment_is_refused_when_cash_is_short(): void
    {
        $board = $this->board($this->west, 3);
        $expense = $this->approved($board, 6_000_000);

        $this->payExpense($board[1], $expense)->assertStatus(409)->assertJsonPath('code', 'insufficient_balance');
        $this->assertSame('disetujui', $this->statusOf('expenses', $expense));
    }

    public function test_a_treasurer_who_benefits_cannot_pay_it(): void
    {
        $board = $this->board($this->west, 3);
        $expense = $this->submit($board[1], $this->west, 100_000, ['is_beneficiary' => true])->json('data.id');
        foreach ($board as $voter) {
            $this->vote($voter, $expense);
        }

        $this->payExpense($board[1], $expense)->assertForbidden()->assertJsonPath('code', 'self_payment');
    }

    public function test_a_chapter_treasurer_records_directly(): void
    {
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $head = $this->officer($this->chapterA, 'ketua_chapter');

        $this->submit($head, $this->chapterA, 100_000)->assertForbidden();
        $this->submit($treasurer, $this->chapterA, 100_000)->assertCreated()->assertJsonPath('data.status', 'tercatat');
        $this->assertSame(4_900_000, $this->balance($this->chapterA));
        $this->assertSame(0, DB::table('expense_approvals')->count());
    }

    public function test_event_cash_is_not_mixed_with_general_cash(): void
    {
        $board = $this->board($this->west, 3);
        $event = $this->account($this->west, 'event');

        $this->submit($board[0], $this->west, 100_000, ['account_id' => $event->id])
            ->assertStatus(422)->assertJsonPath('code', 'account_mismatch');
        $this->submit($board[0], $this->west, 100_000, ['purpose' => 'event'])->assertStatus(422);
        $this->submit($board[0], $this->west, 100_000, ['purpose' => 'event', 'account_id' => $event->id])->assertCreated();
        $this->submit($board[0], $this->west, 100_000, ['account_id' => $this->cash($this->east)->id])->assertStatus(422);
    }

    public function test_resending_the_same_submission_creates_one_expense(): void
    {
        $board = $this->board($this->west, 3);
        $first = $this->submit($board[0], $this->west, 100_000, [], 'sama')->assertCreated()->json('data.id');

        $this->submit($board[0], $this->west, 100_000, [], 'sama')->assertOk()->assertJsonPath('data.id', $first);
        $this->submit($board[0], $this->west, 200_000, [], 'sama')->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
        $this->assertSame(1, DB::table('expenses')->count());
    }

    public function test_submitter_can_cancel_before_payment(): void
    {
        $board = $this->board($this->west, 3);
        $expense = $this->approved($board);

        $this->post_($board[0], "/expenses/{$expense}/cancel")->assertForbidden();
        $this->post_($board[2], "/expenses/{$expense}/cancel")->assertOk()->assertJsonPath('data.status', 'dibatalkan');
        $this->payExpense($board[1], $expense)->assertStatus(409);
    }

    public function test_database_keeps_expense_content_and_votes(): void
    {
        $board = $this->board($this->west, 3);
        $expense = $this->approved($board);

        $this->assertRejectedByDatabase('tidak bisa diubah', fn () => DB::table('expenses')->update(['amount' => 1]));
        $this->assertRejectedByDatabase('tidak boleh dihapus', fn () => DB::table('expenses')->delete());
        $this->assertRejectedByDatabase('sudah diputuskan', fn () => DB::table('expense_approvals')->update(['decision' => 'tolak', 'reason' => 'x']));
        $this->assertRejectedByDatabase('tidak boleh dihapus', fn () => DB::table('expense_approvals')->delete());
    }
}
