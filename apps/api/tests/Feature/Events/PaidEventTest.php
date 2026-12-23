<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\Event;

class PaidEventTest extends PaidTestCase
{
    public function test_a_chapter_cannot_open_sales_without_regional_approval(): void
    {
        $event = $this->event();
        $request = $this->post_($this->head, "/events/{$event}/paid-requests", [
            'reason' => 'Biaya lokasi.', 'ticket_plan' => 'Tiket Rp50.000.',
        ])->assertCreated()->json('data.id');
        $this->move($event, 'open');
        $this->fund($event, 0);
        $type = $this->ticketType($event, open: false);

        $this->post_($this->head, "/ticket-types/{$type}/open")->assertStatus(409)->assertJsonPath('code', 'paid_not_approved');
        $this->buy($this->buyer(), $event, $type)->assertStatus(409)->assertJsonPath('code', 'sales_closed');
        $this->guest('GET', "/events/{$event}/ticket-types")->assertOk()->assertJsonCount(0, 'data');
        $this->post_($this->head, "/paid-requests/{$request}/approve")->assertForbidden();

        $this->post_($this->regionalHead, "/paid-requests/{$request}/approve")->assertOk();
        $this->post_($this->head, "/ticket-types/{$type}/open")->assertOk();
    }

    public function test_the_central_board_needs_no_approval(): void
    {
        $central = $this->officer($this->national, 'ketua_pusat');
        $treasurer = $this->officer($this->national, 'bendahara_pusat');
        $event = $this->event(organization: $this->national, by: $central);
        $this->post_($central, "/events/{$event}/mode", ['mode' => 'berbayar'])->assertOk();
        $this->post_($central, "/events/{$event}/open")->assertOk();
        $this->post_($treasurer, "/events/{$event}/cash")->assertCreated();

        $type = $this->ticketType($event, by: $central);
        $this->buy($this->buyer(), $event, $type)->assertCreated();
    }

    public function test_rejection_returns_the_event_to_free(): void
    {
        $event = $this->event();
        $request = $this->post_($this->head, "/events/{$event}/paid-requests", ['reason' => 'Sewa.', 'ticket_plan' => 'Tiket.'])
            ->assertCreated()->json('data.id');
        $this->assertSame('berbayar', Event::query()->find($event)->mode);
        $this->post_($this->regionalHead, "/paid-requests/{$request}/reject", ['note' => 'Belum perlu.'])->assertOk();
        $this->assertSame('gratis', Event::query()->find($event)->mode);
    }

    public function test_mode_is_locked_after_the_first_registration(): void
    {
        $event = $this->event();
        $this->move($event, 'open');
        $this->rsvp($event)->assertCreated();

        $this->post_($this->head, "/events/{$event}/paid-requests", ['reason' => 'Sewa.', 'ticket_plan' => 'Tiket.'])
            ->assertStatus(409)->assertJsonPath('code', 'event_has_registrations');

        $paid = $this->approvedPaidEvent(['title' => 'Berbayar']);
        $this->buy($this->buyer(), $paid, $this->ticketType($paid))->assertCreated();
        $this->post_($this->head, "/events/{$paid}/mode", ['mode' => 'gratis'])->assertStatus(409);
    }

    public function test_a_free_event_has_no_invoice_ticket_or_account_requirement(): void
    {
        $event = $this->event();
        $this->move($event, 'open');
        $this->rsvp($event)->assertCreated()->assertJsonPath('data.status', 'terdaftar');
        $this->assertDatabaseCount('invoices', 0);

        $this->move($event, 'start', 'finish');
        $report = $this->draftReport($event)->assertCreated()->json('data.id');
        $content = $this->publish($report)->assertOk()->json('data.content');
        $this->assertArrayNotHasKey('tickets', $content);
        $this->assertArrayNotHasKey('sponsors', $content);
    }
}
