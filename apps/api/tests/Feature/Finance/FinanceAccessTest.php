<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Models\OrgUnit;

class FinanceAccessTest extends CashTestCase
{
    public function test_other_organizations_see_and_decide_nothing(): void
    {
        $west = $this->board($this->west, 3);
        $east = $this->board($this->east, 3);
        $expense = $this->submit($west[0], $this->west, 100_000)->json('data.id');
        $account = $this->cash($this->west)->id;

        foreach ([...$east, $this->member()->user] as $outsider) {
            $this->get_($outsider, "/organizations/{$this->west->id}/accounts")->assertNotFound();
            $this->get_($outsider, "/accounts/{$account}/ledger")->assertNotFound();
            $this->get_($outsider, "/organizations/{$this->west->id}/expenses")->assertNotFound();
            $this->get_($outsider, "/expenses/{$expense}")->assertNotFound();
            $this->vote($outsider, $expense)->assertNotFound();
            $this->payExpense($outsider, $expense)->assertNotFound();
            $this->submit($outsider, $this->west, 100_000)->assertNotFound();
        }
    }

    public function test_division_members_submit_but_do_not_see_the_cash_book_or_vote(): void
    {
        $board = $this->board($this->west, 3);
        $unit = OrgUnit::query()->create(['organization_id' => $this->west->id, 'name' => 'Acara', 'function' => 'acara']);
        $term = Term::query()->where('organization_id', $this->west->id)->sole();
        $member = $this->member($this->chapterA);
        $this->assign($this->position($this->west, null, $unit), $term, $member);
        $other = $this->submit($board[0], $this->west, 100_000)->json('data.id');
        $own = $this->submit($member->user, $this->west, 100_000)->assertCreated()->json('data.id');

        $this->get_($member->user, "/organizations/{$this->west->id}/accounts")->assertOk()->assertJsonMissingPath('data.0.balance');
        $this->get_($member->user, "/accounts/{$this->cash($this->west)->id}/ledger")->assertNotFound();
        $this->get_($member->user, "/organizations/{$this->west->id}/expenses")->assertOk()->assertJsonPath('meta.total', 1);
        $this->get_($member->user, "/expenses/{$other}")->assertNotFound();
        $this->vote($member->user, $own)->assertForbidden();
    }

    public function test_an_ended_officer_loses_access(): void
    {
        $board = $this->board($this->west, 4);
        $expense = $this->submit($board[3], $this->west, 100_000)->json('data.id');
        $this->get_($board[3], "/expenses/{$expense}")->assertOk();

        $this->endAssignment($board[3]);

        $this->get_($board[3], "/expenses/{$expense}")->assertNotFound();
        $this->post_($board[3], "/expenses/{$expense}/cancel")->assertNotFound();
    }

    public function test_cash_book_lists_balance_and_the_approval_queue(): void
    {
        $board = $this->board($this->west, 3);
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $this->submit($treasurer, $this->chapterA, 100_000);
        $expense = $this->submit($board[0], $this->west, 100_000)->json('data.id');

        $this->get_($treasurer, "/accounts/{$this->cash($this->chapterA)->id}/ledger")->assertOk()
            ->assertJsonPath('data.0.amount', 100_000)->assertJsonPath('data.0.can_reverse', true)
            ->assertJsonPath('summary.balance', 4_900_000)->assertJsonPath('summary.expense', 100_000);
        $this->get_($board[1], '/me/approvals')->assertOk()->assertJsonPath('data.0.id', $expense)->assertJsonPath('data.0.kind', 'expense');
        $this->get_($board[1], '/me/finance')->assertOk()->assertJsonPath('data.0.organization.id', $this->west->id)
            ->assertJsonPath('data.0.can_record_cash', true);
        $this->vote($board[1], $expense);
        $this->get_($board[1], '/me/approvals')->assertJsonCount(0, 'data');
        $this->assertSame(1, LedgerEntry::query()->count());
    }
}
