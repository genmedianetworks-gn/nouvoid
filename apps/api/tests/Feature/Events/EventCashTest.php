<?php

namespace Tests\Feature\Events;

use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\FinancialAccount;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class EventCashTest extends EventTestCase
{
    public function test_event_cash_is_separate_and_only_the_org_treasurer_opens_it(): void
    {
        $event = $this->event();
        $this->post_($this->head, "/events/{$event}/cash")->assertForbidden();
        $account = $this->fund($event);
        $this->post_($this->treasurer, "/events/{$event}/cash")->assertStatus(409)->assertJsonPath('code', 'event_cash_exists');
        $this->expense($event, $this->treasurer, 300_000)->assertCreated()->assertJsonPath('data.status', 'tercatat');

        $this->assertSame(4_000_000, $this->balance($this->chapterA));
        $this->assertSame(700_000, app(Ledger::class)->balance(FinancialAccount::query()->findOrFail($account)));
        $this->expense($event, $this->treasurer, 800_000)->assertStatus(409)->assertJsonPath('code', 'insufficient_balance');
        $this->submit($this->treasurer, $this->chapterA, 1000, ['purpose' => 'event'])
            ->assertStatus(422)->assertJsonPath('code', 'account_mismatch');
    }

    public function test_money_cannot_be_moved_out_of_event_cash(): void
    {
        $event = $this->event();
        $account = $this->fund($event);
        $this->post_($this->treasurer, "/organizations/{$this->chapterA->id}/transfers", [
            'from_account_id' => $account, 'to_account_id' => $this->cash($this->chapterA)->id, 'amount' => 1000, 'reason' => 'Sisa.',
        ])->assertStatus(409)->assertJsonPath('code', 'event_cash_locked');
    }

    public function test_committee_cash_permission_follows_the_role(): void
    {
        $event = $this->event();
        $this->fund($event);
        $this->move($event, 'open');
        $lead = $this->appoint($event, 'ketua_panitia');
        $cashier = $this->appoint($event, 'bendahara');
        $section = $this->appoint($event, 'seksi');

        $this->expense($event, $section, 1000)->assertForbidden();
        $this->expense($event, $lead, 1000)->assertForbidden();
        $this->expense($event, $this->member()->user, 1000)->assertForbidden();
        $this->expense($event, $this->officer($this->chapterB, 'bendahara_chapter'), 1000)->assertForbidden();
        $this->expense($event, $cashier, 1000)->assertCreated();
        $this->income($event, $section, 1000)->assertForbidden();
        $this->income($event, $lead, 1000)->assertForbidden();
        $this->income($event, $cashier, 1000)->assertCreated();
        $this->get_($cashier, "/events/{$event}/cash")->assertOk()->assertJsonPath('data.balance', 1_000_000);
        $this->get_($section, "/events/{$event}/cash")->assertForbidden();
    }

    public function test_national_event_expense_goes_through_core_board_voting(): void
    {
        $board = $this->board($this->national);
        [$chair, $treasurer] = $board;
        $event = $this->event(['type' => 'event_nasional'], $this->national, $chair);
        $account = $this->post_($treasurer, "/events/{$event}/cash")->assertCreated()->json('data.id');
        $this->income($event, $treasurer, 900_000)->assertCreated();

        $cashier = $this->member();
        $this->post_($chair, "/events/{$event}/committee", ['member_number' => $cashier->member_number, 'role' => 'bendahara'])->assertCreated();
        $expense = $this->expense($event, $cashier->user, 400_000)->assertCreated()->assertJsonPath('data.status', 'diajukan')->json('data.id');
        $this->payExpense($cashier->user, $expense)->assertStatus(409)->assertJsonPath('code', 'not_approved');
        $this->vote($cashier->user, $expense)->assertStatus(403);
        foreach (array_slice($board, 0, 3) as $voter) {
            $this->vote($voter, $expense)->assertOk();
        }
        $this->later(25);
        $this->payExpense($cashier->user, $expense)->assertOk()->assertJsonPath('data.status', 'tercatat');
        $this->assertSame(500_000, app(Ledger::class)->balance(FinancialAccount::query()->findOrFail($account)));
    }

    public function test_budget_realisation_comes_from_the_ledger(): void
    {
        $event = $this->event();
        $this->fund($event);
        $this->post_($this->head, "/events/{$event}/budget-lines", ['category' => 'Konsumsi', 'planned_amount' => 500_000, 'actual' => 1])->assertCreated();
        $this->expense($event, $this->treasurer, 300_000)->assertCreated();
        $this->expense($event, $this->treasurer, 50_000, ['category' => 'parkir'])->assertCreated();

        $budget = $this->get_($this->treasurer, "/events/{$event}/budget-lines")->assertOk()->json('data');
        $this->assertSame([500_000, 300_000, false], [$budget[0]['planned'], $budget[0]['actual'], $budget[0]['outside_plan']]);
        $this->assertSame([0, 50_000, true], [$budget[1]['planned'], $budget[1]['actual'], $budget[1]['outside_plan']]);

        $entry = DB::table('ledger_entries')->where('kind', 'pengeluaran')->where('amount', 300_000)->value('id');
        $this->post_($this->treasurer, "/ledger-entries/{$entry}/reversals", ['amount' => 100_000, 'reason' => 'Salah jumlah.'])->assertCreated();
        $budget = $this->get_($this->treasurer, "/events/{$event}/budget-lines")->json('data');
        $this->assertSame(200_000, $budget[0]['actual']);
    }

    public function test_manual_income_is_append_only_and_reversible(): void
    {
        $event = $this->event();
        $account = $this->fund($event, 0);
        $payments = DB::table('payments')->count();
        $id = $this->income($event, $this->treasurer, 200_000, ['bank_reference' => 'DON 001'], 'kunci-a')->assertCreated()->json('data.id');
        $this->income($event, $this->treasurer, 200_000, ['bank_reference' => 'DON 001'], 'kunci-a')->assertOk()->assertJsonPath('data.id', $id);
        $this->income($event, $this->treasurer, 1000, ['bank_reference' => 'don001'])->assertStatus(409)->assertJsonPath('code', 'bank_reference_used');
        $this->income($event, $this->treasurer, 1000, ['category' => 'sponsor'])->assertStatus(422);
        $this->income($event, $this->treasurer, 1000, ['received_on' => '2026-12-23'])->assertStatus(422);
        $this->assertSame($payments, DB::table('payments')->count());

        $this->assertRejectedByDatabase('hanya bertambah', fn () => DB::table('cash_incomes')->where('id', $id)->update(['amount' => 1]));
        $this->assertRejectedByDatabase('hanya untuk kas event', fn () => DB::table('cash_incomes')->insert([
            'organization_id' => $this->chapterA->id, 'financial_account_id' => $this->cash($this->chapterA)->id, 'category' => 'donasi',
            'amount' => 1, 'received_on' => '2026-12-22', 'description' => 'x', 'created_by' => $this->treasurer->id,
            'idempotency_key' => 'z', 'request_fingerprint' => str_repeat('a', 64),
        ]));

        $entry = DB::table('ledger_entries')->where('cash_income_id', $id)->value('id');
        $this->expense($event, $this->treasurer, 150_000)->assertCreated();
        $this->post_($this->treasurer, "/ledger-entries/{$entry}/reversals", ['amount' => 200_000, 'reason' => 'Salah catat.'])
            ->assertStatus(409)->assertJsonPath('code', 'insufficient_balance');
        $this->post_($this->treasurer, "/ledger-entries/{$entry}/reversals", ['amount' => 50_000, 'reason' => 'Salah catat.'])->assertCreated();
        $this->assertSame(0, app(Ledger::class)->balance(FinancialAccount::query()->findOrFail($account)));
        $this->assertSame(150_000, app(Ledger::class)->summary([$this->chapterA->id], $account)['income']);
    }

    public function test_receipts_are_private_and_checked(): void
    {
        $event = $this->event();
        $this->fund($event);
        $expense = $this->expense($event, $this->treasurer, 1000)->json('data.id');
        $this->actAs($this->treasurer);
        $receipt = $this->post("/api/v1/expenses/{$expense}/receipts", ['image' => $this->proof(7)], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.id');
        $this->post("/api/v1/expenses/{$expense}/receipts", ['image' => UploadedFile::fake()->create('nota.pdf', 10)], ['Accept' => 'application/json'])
            ->assertStatus(422);
        $this->get_($this->treasurer, "/cash-receipts/{$receipt}/url")->assertOk()->assertJsonStructure(['data' => ['url', 'expires_at']]);
        $this->get_($this->officer($this->chapterB, 'bendahara_chapter'), "/cash-receipts/{$receipt}/url")->assertNotFound();
        $this->get_($this->member()->user, "/cash-receipts/{$receipt}/url")->assertNotFound();
        Storage::disk('local')->deleteDirectory('cash-receipts');
    }
}
