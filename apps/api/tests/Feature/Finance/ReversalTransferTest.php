<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\LedgerEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

class ReversalTransferTest extends CashTestCase
{
    private function reversal($user, LedgerEntry $entry, int $amount, string $reason = 'Salah catat.'): TestResponse
    {
        return $this->post_($user, "/ledger-entries/{$entry->id}/reversals", ['amount' => $amount, 'reason' => $reason]);
    }

    /** Pengeluaran chapter langsung tercatat, jadi cara terpendek mendapat entri. */
    private function chapterEntry(int $amount = 300_000): array
    {
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $this->submit($treasurer, $this->chapterA, $amount)->assertCreated();

        return [$treasurer, LedgerEntry::query()->latest('id')->first()];
    }

    public function test_a_reversal_points_to_its_origin_and_happens_once(): void
    {
        [$treasurer, $entry] = $this->chapterEntry();

        $this->reversal($treasurer, $entry, 300_001)->assertStatus(422)->assertJsonPath('code', 'reversal_too_large');
        $this->reversal($treasurer, $entry, 100_000, '')->assertUnprocessable();
        $this->reversal($treasurer, $entry, 100_000)->assertCreated()->assertJsonPath('data.status', 'tercatat');

        $reversal = LedgerEntry::query()->where('kind', 'pembalik')->sole();
        $this->assertSame([$entry->id, 'masuk', 100_000, 'Salah catat.'], [$reversal->reverses_entry_id, $reversal->direction, $reversal->amount, $reversal->reason]);
        $this->assertSame(4_800_000, $this->balance($this->chapterA));
        $this->reversal($treasurer, $entry, 1)->assertStatus(409)->assertJsonPath('code', 'already_reversed');
        $this->reversal($treasurer, $reversal, 1)->assertStatus(422)->assertJsonPath('code', 'not_reversible');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ledger.reversed')->count());
    }

    public function test_database_enforces_reversal_rules(): void
    {
        [, $entry] = $this->chapterEntry();
        $row = [
            'organization_id' => $entry->organization_id, 'financial_account_id' => $entry->financial_account_id,
            'entry_date' => '2026-12-22', 'direction' => 'masuk', 'amount' => 300_000, 'kind' => 'pembalik',
            'category' => 'uji', 'description' => 'uji', 'reason' => 'uji', 'reverses_entry_id' => $entry->id,
        ];
        $insert = fn (array $change) => fn () => DB::table('ledger_entries')->insert($change + $row);

        $this->assertRejectedByDatabase('melebihi', $insert(['amount' => 300_001]));
        $this->assertRejectedByDatabase('berlawanan', $insert(['direction' => 'keluar']));
        DB::table('ledger_entries')->insert($row);
        $this->assertRejectedByDatabase('ledger_entries_one_reversal', $insert(['amount' => 1]));
    }

    public function test_payment_entries_cannot_be_reversed_in_this_stage(): void
    {
        $member = $this->member();
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $payment = $this->pay($member->user, $this->invoice($member, $this->chapterA))->json('data.id');
        $this->verify($treasurer, $payment)->assertOk();
        $entry = LedgerEntry::query()->sole();

        $this->reversal($treasurer, $entry, 1_000)->assertStatus(422)->assertJsonPath('code', 'payment_not_reversible');
        $this->assertRejectedByDatabase('tidak bisa dibalik', fn () => DB::table('ledger_entries')->insert([
            'organization_id' => $entry->organization_id, 'financial_account_id' => $entry->financial_account_id,
            'entry_date' => '2026-12-22', 'direction' => 'keluar', 'amount' => 1, 'kind' => 'pembalik',
            'category' => 'uji', 'description' => 'uji', 'reason' => 'uji', 'reverses_entry_id' => $entry->id,
        ]));
    }

    public function test_regional_reversal_is_voted_on_before_it_is_recorded(): void
    {
        $board = $this->board($this->west, 3);
        $expense = $this->submit($board[2], $this->west, 500_000)->json('data.id');
        foreach ($board as $voter) {
            $this->vote($voter, $expense);
        }
        $this->payExpense($board[1], $expense)->assertOk();
        $entry = LedgerEntry::query()->sole();

        $id = $this->reversal($board[1], $entry, 500_000)->assertCreated()->assertJsonPath('data.status', 'diajukan')->json('data.id');
        $this->post_($board[1], "/reversals/{$id}/record")->assertStatus(409)->assertJsonPath('code', 'not_approved');
        $this->assertSame(4_500_000, $this->balance($this->west));
        foreach ($board as $voter) {
            $this->post_($voter, "/reversals/{$id}/votes", ['decision' => 'setuju'])->assertOk();
        }
        $this->post_($board[1], "/reversals/{$id}/record")->assertOk()->assertJsonPath('data.status', 'tercatat');

        $this->assertSame(5_000_000, $this->balance($this->west));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ledger.reversal_requested')->count());
    }

    public function test_transfer_makes_a_pair_that_is_not_income_and_reverses_as_a_pair(): void
    {
        $treasurer = $this->officer($this->west, 'bendahara_regional');
        $general = $this->cash($this->west);
        $event = $this->account($this->west, 'event', 0);
        $transfer = fn (array $data = [], ?string $key = null) => $this->post_($treasurer, "/organizations/{$this->west->id}/transfers", $data + [
            'from_account_id' => $general->id, 'to_account_id' => $event->id, 'amount' => 1_000_000, 'reason' => 'Modal event.',
        ], $key);

        $transfer(['to_account_id' => $this->cash($this->east)->id])->assertStatus(422);
        $transfer(['to_account_id' => $general->id])->assertUnprocessable();
        $transfer(['amount' => 9_000_000])->assertStatus(409)->assertJsonPath('code', 'insufficient_balance');
        $transfer([], 'satu')->assertCreated();
        $transfer([], 'satu')->assertOk();
        DB::statement('set constraints all immediate');
        DB::statement('set constraints all deferred');

        $legs = LedgerEntry::query()->orderBy('id')->get();
        $this->assertSame([['keluar', 1_000_000], ['masuk', 1_000_000]], $legs->map(fn ($e) => [$e->direction, $e->amount])->all());
        $this->assertSame($legs[0]->transfer_id, $legs[1]->transfer_id);
        $summary = app(Ledger::class)->summary([$this->west->id]);
        $this->assertSame([0, 0, 5_000_000], [$summary['income'], $summary['expense'], $summary['balance']]);

        // Regional membalik lewat voting.
        $board = [$this->officer($this->west, 'ketua_regional'), $treasurer, $this->inti($this->west)];
        $id = $this->reversal($treasurer, $legs[0], 400_000)->assertStatus(422)->json('code');
        $this->assertSame('transfer_reversal_in_full', $id);
        $id = $this->reversal($treasurer, $legs[1], 1_000_000)->assertCreated()->json('data.id');
        foreach ($board as $voter) {
            $this->post_($voter, "/reversals/{$id}/votes", ['decision' => 'setuju'])->assertOk();
        }
        $this->post_($treasurer, "/reversals/{$id}/record")->assertOk();
        DB::statement('set constraints all immediate');

        $this->assertSame(2, LedgerEntry::query()->where('kind', 'pembalik')->count());
        $this->assertSame([5_000_000, 0], [$this->balance($this->west), $this->balance($this->west, 'event')]);
        $summary = app(Ledger::class)->summary([$this->west->id]);
        $this->assertSame([0, 0], [$summary['income'], $summary['expense']]);
    }

    public function test_database_refuses_a_one_sided_transfer(): void
    {
        $general = $this->cash($this->west);
        $event = $this->account($this->west, 'event', 0);
        $user = $this->officer($this->west, 'bendahara_regional');

        $this->assertRejectedByDatabase('dua entri', function () use ($general, $event, $user) {
            $id = DB::table('transfers')->insertGetId([
                'organization_id' => $this->west->id, 'from_account_id' => $general->id, 'to_account_id' => $event->id,
                'amount' => 1000, 'reason' => 'uji', 'created_by' => $user->id, 'idempotency_key' => 'x', 'request_fingerprint' => str_repeat('a', 64),
            ]);
            DB::table('ledger_entries')->insert([
                'organization_id' => $this->west->id, 'financial_account_id' => $general->id, 'entry_date' => '2026-12-22',
                'direction' => 'keluar', 'amount' => 1000, 'kind' => 'transfer', 'category' => 'transfer',
                'description' => 'uji', 'transfer_id' => $id,
            ]);
            DB::statement('set constraints all immediate');
        });
    }
}
