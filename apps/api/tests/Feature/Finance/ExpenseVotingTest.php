<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\ExpenseApproval;
use Illuminate\Support\Facades\DB;

class ExpenseVotingTest extends CashTestCase
{
    public function test_two_approvals_are_not_enough_and_the_third_approves(): void
    {
        [$head, $treasurer, $a] = $this->board($this->west, 5);
        $expense = $this->submit($a, $this->west, 500_000)->assertCreated()->json('data.id');
        $this->assertSame(5, ExpenseApproval::query()->where('expense_id', $expense)->count());

        $this->vote($head, $expense)->assertOk();
        $this->vote($treasurer, $expense)->assertOk();
        $this->assertSame('diajukan', $this->statusOf('expenses', $expense));

        $this->vote($a, $expense)->assertOk();
        $this->assertSame('disetujui', $this->statusOf('expenses', $expense));
        $this->assertSame(5_000_000, $this->balance($this->west));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'expense.approved')->count());
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'expense.voted')->count());
    }

    public function test_with_ten_voters_three_approvals_wait_for_the_deadline_then_pass(): void
    {
        $board = $this->board($this->west, 10);
        $expense = $this->submit($board[9], $this->west, 500_000)->json('data.id');
        foreach ([0, 1, 2] as $i) {
            $this->vote($board[$i], $expense)->assertOk();
        }
        $this->assertSame('diajukan', $this->statusOf('expenses', $expense));

        $this->later(25);
        $this->artisan('finance:resolve-voting')->assertSuccessful();

        $this->assertSame('disetujui', $this->statusOf('expenses', $expense));
        $this->assertSame(7, ExpenseApproval::query()->where('source', 'otomatis')->where('decision', 'setuju')->count());
        $this->assertSame(3, ExpenseApproval::query()->where('source', 'aktif')->count());
    }

    public function test_automatic_approvals_do_not_count_toward_the_minimum_of_three(): void
    {
        $board = $this->board($this->west, 5);
        $expense = $this->submit($board[4], $this->west, 500_000)->json('data.id');
        $this->vote($board[0], $expense);
        $this->vote($board[1], $expense);

        $this->later(25);
        $this->artisan('finance:resolve-voting')->assertSuccessful();

        $this->assertSame('ditolak', $this->statusOf('expenses', $expense));
        $this->assertStringContainsString('Kuorum', DB::table('expenses')->value('rejection_reason'));
    }

    public function test_rejection_is_immediate_once_it_cannot_pass(): void
    {
        $board = $this->board($this->west, 5);
        $expense = $this->submit($board[4], $this->west, 500_000)->json('data.id');

        $this->vote($board[0], $expense, 'tolak')->assertUnprocessable();
        foreach ([0, 1, 2] as $i) {
            $this->vote($board[$i], $expense, 'tolak', 'Belum perlu.')->assertOk();
        }

        $this->assertSame('ditolak', $this->statusOf('expenses', $expense));
        $this->vote($board[3], $expense)->assertStatus(409)->assertJsonPath('code', 'voting_closed');
    }

    public function test_late_votes_are_refused_and_a_voter_votes_once(): void
    {
        $board = $this->board($this->west, 5);
        $expense = $this->submit($board[4], $this->west, 500_000)->json('data.id');
        $this->vote($board[0], $expense)->assertOk();
        $this->vote($board[0], $expense)->assertStatus(409)->assertJsonPath('code', 'already_voted');

        $this->later(25);
        $this->vote($board[1], $expense)->assertStatus(409)->assertJsonPath('code', 'voting_closed');
    }

    public function test_one_million_needs_every_voter_and_never_auto_approves(): void
    {
        $board = $this->board($this->west, 5);
        $expense = $this->submit($board[4], $this->west, 1_000_000)->json('data.id');
        foreach ([0, 1, 2, 3] as $i) {
            $this->vote($board[$i], $expense)->assertOk();
        }

        $this->later(48);
        $this->artisan('finance:resolve-voting')->assertSuccessful();
        $this->assertSame('diajukan', $this->statusOf('expenses', $expense));
        $this->get_($board[0], "/expenses/{$expense}")->assertJsonPath('data.awaiting_extra', true);
        $this->assertSame(0, ExpenseApproval::query()->where('source', 'otomatis')->count());

        $this->vote($board[4], $expense)->assertOk();
        $this->assertSame('disetujui', $this->statusOf('expenses', $expense));
    }

    public function test_one_rejection_sinks_a_large_expense(): void
    {
        $board = $this->board($this->west, 5);
        $expense = $this->submit($board[4], $this->west, 2_000_000)->json('data.id');
        foreach ([0, 1, 2, 3] as $i) {
            $this->vote($board[$i], $expense);
        }
        $this->vote($board[4], $expense, 'tolak', 'Terlalu mahal.')->assertOk();

        $this->assertSame('ditolak', $this->statusOf('expenses', $expense));
    }

    public function test_head_can_excuse_a_voter_on_a_large_expense_only(): void
    {
        [$head, $treasurer, $a, $b] = $this->board($this->west, 4);
        $large = $this->submit($a, $this->west, 1_500_000)->json('data.id');
        $small = $this->submit($a, $this->west, 100_000)->json('data.id');
        $row = fn (int $expense, $user) => ExpenseApproval::query()->where('expense_id', $expense)->where('user_id', $user->id)->value('id');
        $excuse = fn ($by, int $expense, $whom) => $this->post_($by, "/expenses/{$expense}/approvals/{$row($expense, $whom)}/excuse", ['reason' => 'Sedang dirawat.']);

        $excuse($treasurer, $large, $b)->assertForbidden();
        $excuse($head, $large, $head)->assertForbidden();
        $excuse($head, $small, $b)->assertStatus(422);
        foreach ([$head, $treasurer, $a] as $user) {
            $this->vote($user, $large)->assertOk();
        }
        $excuse($head, $large, $b)->assertOk();

        $this->assertSame('disetujui', $this->statusOf('expenses', $large));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'expense.approver_excused')->count());
    }

    public function test_beneficiary_must_be_declared(): void
    {
        $board = $this->board($this->west, 3);

        $this->submit($board[0], $this->west, 100_000, ['is_beneficiary' => null])
            ->assertUnprocessable()->assertJsonValidationErrorFor('is_beneficiary');
        $this->submit($board[0], $this->west, 100_000, ['is_beneficiary' => true])->assertCreated()
            ->assertJsonPath('data.submitter_is_beneficiary', true);
    }

    public function test_voter_list_is_frozen_and_an_ended_term_loses_the_vote(): void
    {
        $board = $this->board($this->west, 6);
        $expense = $this->submit($board[0], $this->west, 500_000)->json('data.id');
        $this->vote($board[5], $expense)->assertOk();

        $late = $this->inti($this->west);
        $this->endAssignment($board[5]);
        $this->endAssignment($board[4]);

        $this->vote($late, $expense)->assertForbidden();
        $this->vote($board[4], $expense)->assertNotFound();
        // Enam dibekukan, satu gugur sebelum memilih; suara yang sudah masuk tetap dihitung.
        $this->get_($board[0], "/expenses/{$expense}")
            ->assertJsonPath('data.tally.approve', 1)->assertJsonPath('data.tally.waiting', 4);
    }

    public function test_an_organization_with_fewer_than_three_voters_cannot_submit(): void
    {
        $board = $this->board($this->west, 2);

        $this->submit($board[0], $this->west, 100_000)->assertStatus(422)->assertJsonPath('code', 'not_enough_approvers');
        $this->assertSame(0, DB::table('expenses')->count());
    }

    public function test_thresholds_come_from_rule_settings_and_are_frozen_per_expense(): void
    {
        $board = $this->board($this->west, 5);
        $old = $this->submit($board[0], $this->west, 500_000)->json('data.id');
        DB::table('rule_settings')->insert([
            ['key' => 'expense.extra_approval_threshold', 'value' => '500000', 'effective_from' => '2026-12-01'],
            ['key' => 'expense.voting_hours', 'value' => '48', 'effective_from' => '2026-12-01'],
        ]);
        $new = $this->submit($board[0], $this->west, 500_000)->json('data.id');

        $this->assertSame([false, true], DB::table('expenses')->orderBy('id')->pluck('requires_unanimous')->all());
        $this->later(30);
        $this->artisan('finance:resolve-voting')->assertSuccessful();
        $this->assertSame(['ditolak', 'diajukan'], [$this->statusOf('expenses', $old), $this->statusOf('expenses', $new)]);
    }
}
