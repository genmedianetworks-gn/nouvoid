<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\LedgerEntry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

class LedgerTest extends CashTestCase
{
    protected int $openingBalance = 0;

    private function verifiedPayment(array $data = []): int
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $payment = $this->pay($member->user, $invoice, $data)->assertCreated()->json('data.id');
        $this->verify($treasurer, $payment)->assertOk();
        $this->verify($treasurer, $payment)->assertStatus(409);

        return $payment;
    }

    public function test_verified_payment_creates_exactly_one_incoming_entry(): void
    {
        $payment = $this->verifiedPayment(['amount' => 70_000]);

        $entry = LedgerEntry::query()->sole();
        $this->assertSame(
            ['masuk', 'pembayaran', 70_000, $payment, '2026-12-20', 'perpanjangan', false],
            [$entry->direction, $entry->kind, $entry->amount, $entry->payment_id, $entry->entry_date->toDateString(), $entry->category, $entry->restricted],
        );
        $this->assertSame(70_000, $this->balance($this->chapterA));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ledger.posted')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'payment.verified')->count());
    }

    public function test_rejected_payment_reaches_no_ledger(): void
    {
        $member = $this->member();
        $payment = $this->pay($member->user, $this->invoice($member, $this->chapterA))->json('data.id');
        $this->reject($this->officer($this->chapterA, 'bendahara_chapter'), $payment)->assertOk();

        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_entries_cannot_be_changed_or_deleted(): void
    {
        $this->verifiedPayment();
        $entry = LedgerEntry::query()->sole();

        foreach ([fn () => $entry->update(['amount' => 1]), fn () => $entry->delete()] as $write) {
            try {
                $write();
                $this->fail('Model seharusnya menolak.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        // Pemeriksaan pasangan yang ditunda harus jalan dulu; TRUNCATE menolak selagi masih antre.
        DB::statement('set constraints all immediate');
        foreach ([
            fn () => DB::table('ledger_entries')->update(['amount' => 1]),
            fn () => DB::table('ledger_entries')->delete(),
            fn () => DB::statement('truncate ledger_entries cascade'),
        ] as $write) {
            $this->assertRejectedByDatabase('hanya bertambah', $write);
        }
        $this->assertRejectedByDatabase('hanya bertambah', fn () => DB::statement('truncate audit_logs'));
    }

    public function test_database_refuses_a_second_entry_for_the_same_payment(): void
    {
        $this->verifiedPayment();
        $row = (array) DB::table('ledger_entries')->first();
        unset($row['id']);

        $this->assertRejectedByDatabase('ledger_entries_one_per_payment', fn () => DB::table('ledger_entries')->insert($row));
    }

    public function test_opening_balance_is_locked_and_counts_toward_the_balance(): void
    {
        $account = $this->account($this->chapterA, 'event', 250_000);

        $this->assertSame(250_000, app(Ledger::class)->balance($account));
        $this->assertRejectedByDatabase('saldo awal', fn () => DB::table('financial_accounts')->where('id', $account->id)->update(['opening_balance' => 1]));
    }

    public function test_database_refuses_an_entry_that_would_make_cash_negative(): void
    {
        $account = $this->cash($this->chapterA);

        $this->expectException(QueryException::class);
        LedgerEntry::query()->create([
            'organization_id' => $this->chapterA->id, 'financial_account_id' => $account->id, 'entry_date' => '2026-12-22',
            'direction' => 'keluar', 'amount' => 1, 'kind' => 'pengeluaran', 'category' => 'uji', 'description' => 'uji',
        ]);
    }

    public function test_payments_verified_before_this_stage_are_posted_once(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);
        $this->pay($member->user, $invoice)->assertCreated();
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        DB::table('payments')->update(['status' => 'terverifikasi', 'verified_by' => $treasurer->id, 'verified_at' => now()]);

        $migration = require database_path('migrations/2026_12_22_400004_lock_cash_and_post_old_payments.php');
        $migration->postVerifiedPayments();
        $migration->postVerifiedPayments();

        $entry = LedgerEntry::query()->sole();
        $this->assertSame([50_000, 'pembayaran', '2026-12-20'], [$entry->amount, $entry->kind, $entry->entry_date->toDateString()]);
    }
}
