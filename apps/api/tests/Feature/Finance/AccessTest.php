<?php

namespace Tests\Feature\Finance;

use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Models\Term;
use Illuminate\Support\Carbon;

class AccessTest extends FinanceTestCase
{
    /** @return array{0: Invoice, 1: int, 2: User} */
    private function pendingInChapterA(): array
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);

        return [$invoice, $this->pay($member->user, $invoice)->assertCreated()->json('data.id'), $member->user];
    }

    public function test_treasurer_of_another_chapter_sees_and_does_nothing(): void
    {
        [$invoice, $payment] = $this->pendingInChapterA();
        $treasurerB = $this->officer($this->chapterB, 'bendahara_chapter');

        $this->actAs($treasurerB);
        $this->getJson('/api/v1/payments/pending')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/invoices/{$invoice->id}")->assertNotFound();
        $this->getJson("/api/v1/payments/{$payment}/proof-url")->assertNotFound();
        $this->verify($treasurerB, $payment)->assertNotFound();
        $this->reject($treasurerB, $payment)->assertNotFound();
    }

    public function test_queue_lists_only_the_treasurers_own_organization(): void
    {
        [, $payment] = $this->pendingInChapterA();
        $member = $this->member($this->chapterB);
        $this->pay($member->user, $this->invoice($member, $this->chapterB))->assertCreated();

        $this->actAs($this->officer($this->chapterA, 'bendahara_chapter'));

        $this->getJson('/api/v1/payments/pending')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $payment)->assertJsonPath('data.0.can_verify', true);
    }

    public function test_ordinary_user_cannot_touch_another_persons_bill_or_proof(): void
    {
        [$invoice, $payment] = $this->pendingInChapterA();
        $stranger = $this->member()->user;

        $this->actAs($stranger);
        $this->getJson('/api/v1/me/invoices')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/invoices/{$invoice->id}")->assertNotFound();
        $this->getJson("/api/v1/payments/{$payment}/proof-url")->assertNotFound();
        $this->pay($stranger, $invoice, [], $this->proof(500))->assertNotFound();
        $this->verify($stranger, $payment)->assertNotFound();
    }

    public function test_payer_sees_but_cannot_verify(): void
    {
        [$invoice, $payment, $payer] = $this->pendingInChapterA();

        $this->actAs($payer);
        $this->getJson("/api/v1/invoices/{$invoice->id}")->assertOk()->assertJsonPath('data.payments.0.can_verify', false);
        $this->verify($payer, $payment)->assertForbidden();
    }

    public function test_treasurer_cannot_verify_their_own_payment(): void
    {
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $invoice = $this->invoice($treasurer->memberProfile, $this->chapterA);
        $payment = $this->pay($treasurer, $invoice)->assertCreated()->json('data.id');

        $this->verify($treasurer, $payment)->assertForbidden()->assertJsonPath('code', 'self_verification');
        $this->reject($treasurer, $payment)->assertForbidden();
        $this->verify($this->officer($this->chapterA, 'ketua_chapter'), $payment)->assertOk();
    }

    public function test_proof_link_is_temporary_and_path_is_never_sent(): void
    {
        [$invoice, $payment, $payer] = $this->pendingInChapterA();
        $this->actAs($payer);

        $detail = $this->getJson("/api/v1/invoices/{$invoice->id}")->getContent();
        $this->assertStringNotContainsString('payment-proofs', $detail);
        $url = $this->getJson("/api/v1/payments/{$payment}/proof-url")->assertOk()->json('data.url');

        $this->get($url)->assertOk();
        $this->get(strtok($url, '?'))->assertForbidden();
        Carbon::setTestNow(now()->addMinutes(6));
        $this->get($url)->assertForbidden();
    }

    public function test_chapter_amounts_reach_only_the_head_and_the_receiving_regional(): void
    {
        [$invoice, $head] = $this->chapterDue();
        $hidden = [
            $this->officer($this->chapterA, 'bendahara_chapter'),
            $this->officer($this->chapterB, 'ketua_chapter'),
            $this->officer($this->east, 'bendahara_regional'),
            $this->member()->user,
            User::factory()->create(),
        ];

        foreach ($hidden as $user) {
            $this->actAs($user);
            $this->getJson('/api/v1/me/invoices')->assertOk()->assertJsonCount(0, 'data');
            $this->getJson("/api/v1/invoices/{$invoice->id}")->assertNotFound();
        }

        $this->actAs($head);
        $this->getJson('/api/v1/me/invoices')->assertOk()->assertJsonPath('data.0.amount', 100_000);
        $this->actAs($this->officer($this->west, 'bendahara_regional'));
        $this->getJson("/api/v1/invoices/{$invoice->id}")->assertOk()->assertJsonPath('data.can_pay', false);
    }

    public function test_guests_get_nothing(): void
    {
        $this->getJson('/api/v1/me/invoices')->assertUnauthorized();
        $this->getJson('/api/v1/payments/pending')->assertUnauthorized();
    }

    public function test_finished_term_removes_the_right_to_verify(): void
    {
        [, $payment] = $this->pendingInChapterA();
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        Term::query()->where('organization_id', $this->chapterA->id)->update(['ends_on' => '2026-12-21']);

        $this->actAs($treasurer);
        $this->getJson('/api/v1/payments/pending')->assertJsonCount(0, 'data');
        $this->verify($treasurer, $payment)->assertNotFound();
    }

    public function test_suspended_head_can_still_pay_but_inactive_cannot(): void
    {
        [$invoice, $head] = $this->chapterDue();

        $this->chapterA->update(['status' => 'ditangguhkan', 'status_reason' => 'Uji']);
        $this->actAs($head);
        $this->getJson("/api/v1/invoices/{$invoice->id}")->assertOk()->assertJsonPath('data.can_pay', true);
        $this->pay($head, $invoice)->assertCreated();

        $this->chapterA->update(['status' => 'nonaktif']);
        $this->actAs($head);
        $this->getJson("/api/v1/invoices/{$invoice->id}")->assertNotFound();
    }

    public function test_client_supplied_organization_or_role_changes_nothing(): void
    {
        [, $payment] = $this->pendingInChapterA();
        $treasurerB = $this->officer($this->chapterB, 'bendahara_chapter');
        $claim = ['organization_id' => $this->chapterA->id, 'role' => 'bendahara_chapter'];

        $this->verify($treasurerB, $payment, $claim)->assertNotFound();
        $this->getJson('/api/v1/payments/pending?organization_id='.$this->chapterA->id)->assertJsonCount(0, 'data');
    }
}
