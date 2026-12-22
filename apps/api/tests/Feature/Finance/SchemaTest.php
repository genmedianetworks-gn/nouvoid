<?php

namespace Tests\Feature\Finance;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Constraint harus menolak walau layanan dilewati. */
class SchemaTest extends FinanceTestCase
{
    private function assertRejected(callable $write): void
    {
        try {
            DB::transaction($write);
            $this->fail('Database seharusnya menolak.');
        } catch (QueryException $e) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_database_guards_invoices_payments_and_rules(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $payment = $this->pay($member->user, $invoice)->json('data.id');
        $invoices = fn () => DB::table('invoices')->where('id', $invoice->id);
        $payments = fn () => DB::table('payments')->where('id', $payment);
        $done = ['status' => 'terverifikasi', 'verified_at' => now()];

        $this->assertRejected(fn () => $payments()->update($done));
        $this->assertRejected(fn () => $payments()->update($done + ['verified_by' => $member->user_id]));
        $this->assertRejected(fn () => $payments()->update(['amount' => 1]));
        $this->assertRejected(fn () => $invoices()->update(['amount' => 1]));
        $this->assertRejected(fn () => $invoices()->update(['status' => 'lunas']));
        $this->assertRejected(fn () => $invoices()->delete());
        $this->assertRejected(fn () => $payments()->delete());
        $this->assertRejected(fn () => DB::table('payment_proofs')->update(['sha256' => str_repeat('a', 64)]));
        $this->assertRejected(fn () => DB::table('fee_schedules')->update(['amount' => 1]));
        $this->assertRejected(fn () => DB::table('rule_settings')->delete());

        $this->verify($treasurer, $payment)->assertOk();
        $this->assertRejected(fn () => $payments()->update(['bank_reference' => 'lain']));
        $this->assertRejected(fn () => $invoices()->update(['paid_amount' => 0, 'status' => 'terbit']));
    }

    public function test_database_refuses_a_second_pending_payment_and_a_foreign_account(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);
        $this->pay($member->user, $invoice)->assertCreated();
        $row = (array) DB::table('payments')->first();
        unset($row['id']);

        $this->assertRejected(fn () => DB::table('payments')->insert($row));

        $copy = (array) DB::table('invoices')->first();
        unset($copy['id']);
        $foreign = DB::table('financial_accounts')->where('organization_id', $this->chapterB->id)->value('id');
        $this->assertRejected(fn () => DB::table('invoices')->insert(
            ['number' => 'X', 'idempotency_key' => 'x', 'reference_id' => 99, 'financial_account_id' => $foreign] + $copy
        ));
    }
}
