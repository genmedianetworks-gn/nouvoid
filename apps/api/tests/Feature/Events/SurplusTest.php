<?php

namespace Tests\Feature\Events;

use App\Models\User;

class SurplusTest extends PaidTestCase
{
    private function surplus(int $event, ?User $by = null, ?string $key = null)
    {
        return $this->post_($by ?? $this->treasurer, "/events/{$event}/surplus-transfers", [], $key);
    }

    public function test_surplus_moves_only_after_publication_and_is_not_new_income(): void
    {
        $event = $this->approvedPaidEvent();
        $type = $this->ticketType($event);
        $this->paidTicket($this->buyer(), $event, $type);
        [, $invoice] = $this->billed($event, $this->tier($event));
        $payment = $this->pay($this->treasurer, $invoice, [], $this->image())->assertCreated()->json('data.id');
        $this->verify($this->head, $payment)->assertOk();
        $this->move($event, 'start');

        $this->expense($event, $this->treasurer, 100_000)->assertCreated();
        $this->surplus($event)->assertStatus(409)->assertJsonPath('code', 'report_not_published');

        $this->move($event, 'finish');
        $report = $this->draftReport($event)->assertCreated()->json('data.id');
        $content = $this->publish($report)->assertOk()->json('data.content');
        $this->assertSame(550_000, $content['summary']['income']);
        $this->assertSame(1, $content['tickets']['sold']);
        $this->assertSame(500_000, $content['sponsors']['total']);
        $this->assertSame('PT Contoh Sejahtera', $content['sponsors']['rows'][0]['name']);

        $general = $this->balance($this->chapterA);
        $this->surplus($event, key: 'sisa-1')->assertCreated()->assertJsonPath('data.amount', 450_000);
        $this->surplus($event, key: 'sisa-1')->assertOk();
        $this->assertSame($general + 450_000, $this->balance($this->chapterA));
        $this->assertSame(0, $this->eventBalance($event));
        $this->assertDatabaseCount('event_surplus_transfers', 1);
        $this->assertDatabaseMissing('ledger_entries', ['category' => 'sisa_dana_event', 'kind' => 'pemasukan']);

        $view = $this->get_($this->treasurer, "/event-reports/{$report}")->assertOk();
        $view->assertJsonPath('data.content.surplus_transfers.0.amount', 450_000)
            ->assertJsonPath('data.content.summary.income', 550_000)->assertJsonPath('data.changed_since_publish', false);
    }

    public function test_an_unverified_payment_blocks_the_transfer(): void
    {
        $event = $this->openEvent();
        [, $invoice] = $this->billed($event, $this->tier($event));
        $payment = $this->pay($this->treasurer, $invoice, ['amount' => 200_000], $this->image())->assertCreated()->json('data.id');
        $this->verify($this->head, $payment)->assertOk();
        $this->move($event, 'start', 'finish');
        $report = $this->draftReport($event)->assertCreated()->json('data.id');
        $this->publish($report)->assertOk();

        $this->pay($this->treasurer, $invoice->refresh(), ['amount' => 100_000], $this->image())->assertCreated();
        $this->surplus($event)->assertStatus(409)->assertJsonPath('code', 'pending_obligations');
    }

    public function test_money_from_an_agreement_that_forbids_transfer_stays_in_the_event_cash(): void
    {
        $event = $this->openEvent();
        [, $invoice] = $this->billed($event, $this->tier($event), ['surplus_transfer_allowed' => false]);
        $payment = $this->pay($this->treasurer, $invoice, [], $this->image())->assertCreated()->json('data.id');
        $this->verify($this->head, $payment)->assertOk();
        $this->move($event, 'start', 'finish');
        $this->publish($this->draftReport($event)->assertCreated()->json('data.id'))->assertOk();

        $this->surplus($event)->assertStatus(409)->assertJsonPath('code', 'nothing_to_transfer');
        $this->assertSame(500_000, $this->eventBalance($event));
    }
}
