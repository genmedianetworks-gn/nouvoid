<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\EventRegistration;

class TicketTest extends PaidTestCase
{
    public function test_qr_exists_only_after_payment_and_unpaid_tickets_cannot_check_in(): void
    {
        $event = $this->approvedPaidEvent();
        $type = $this->ticketType($event);
        $user = $this->buyer();
        $this->rsvp($event)->assertStatus(409)->assertJsonPath('code', 'paid_event');
        $this->buy($user, $event, $type, data: ['accept_refund_policy' => false])->assertStatus(422)->assertJsonPath('code', 'policy_not_accepted');

        $ticket = $this->buy($user, $event, $type)->assertCreated()->assertJsonPath('data.status', 'menunggu_bayar')
            ->assertJsonPath('data.qr', null)->json('data');
        $this->move($event, 'start');
        $this->checkIn($event, ['registration_id' => $ticket['id']])->assertStatus(409)->assertJsonPath('code', 'ticket_not_paid');

        $model = EventRegistration::query()->find($ticket['id']);
        $payment = $this->pay($user, $model->invoice, [], $this->image())->assertCreated()->json('data.id');
        $this->get_($user, "/tickets/{$ticket['id']}")->assertJsonPath('data.qr', null);
        $this->verify($this->treasurer, $payment)->assertOk();

        $qr = $this->get_($user, "/tickets/{$ticket['id']}")->assertJsonPath('data.status', 'lunas')->json('data.qr');
        $this->checkIn($event, ['code' => $qr])->assertOk()->assertJsonPath('data.status', 'hadir');
        $this->assertSame(50_000, $this->eventBalance($event));
        $this->assertDatabaseHas('ledger_entries', ['registration_id' => $ticket['id'], 'category' => 'tiket_event']);
        $this->get_($this->buyer(), "/tickets/{$ticket['id']}")->assertNotFound();
    }

    public function test_quota_is_held_until_the_deadline_then_released(): void
    {
        $event = $this->approvedPaidEvent();
        $type = $this->ticketType($event, ['quota' => 1, 'payment_hours' => 2]);
        $first = $this->buy($this->buyer(), $event, $type)->assertCreated()->json('data.id');
        $this->buy($this->buyer(), $event, $type)->assertStatus(409)->assertJsonPath('code', 'sold_out');

        $this->later(3);
        $this->buy($this->buyer(), $event, $type)->assertCreated();
        $expired = EventRegistration::query()->find($first);
        $this->assertSame('batal', $expired->status);
        $this->assertSame('kedaluwarsa', $expired->invoice->status->value);
    }

    public function test_a_proof_sent_in_time_keeps_the_seat_and_the_daily_expiry_ignores_tickets(): void
    {
        $event = $this->approvedPaidEvent();
        $type = $this->ticketType($event, ['quota' => 1, 'payment_hours' => 2]);
        $user = $this->buyer();
        $id = $this->buy($user, $event, $type)->assertCreated()->json('data.id');
        $this->pay($user, EventRegistration::query()->find($id)->invoice, [], $this->image())->assertCreated();

        $this->later(72);
        $this->artisan('invoices:expire');
        $this->artisan('tickets:release-expired');
        $this->assertSame('menunggu_bayar', EventRegistration::query()->find($id)->status);
        $this->buy($this->buyer(), $event, $type)->assertStatus(409);
    }

    public function test_one_account_buys_several_tickets_up_to_the_unpaid_limit(): void
    {
        $event = $this->approvedPaidEvent();
        $type = $this->ticketType($event);
        $user = $this->buyer();
        foreach (['Ani', 'Budi', 'Cici'] as $name) {
            $this->buy($user, $event, $type, data: ['attendee_name' => $name])->assertCreated();
        }
        $this->buy($user, $event, $type)->assertStatus(409)->assertJsonPath('code', 'too_many_unpaid');
        $this->get_($user, '/me/tickets')->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_the_same_key_does_not_create_a_second_ticket_and_price_locks_after_a_sale(): void
    {
        $event = $this->approvedPaidEvent();
        $type = $this->ticketType($event);
        $user = $this->buyer();
        $first = $this->buy($user, $event, $type, 'kunci-tiket')->assertCreated()->json('data.id');
        $this->buy($user, $event, $type, 'kunci-tiket')->assertOk()->assertJsonPath('data.id', $first);

        $this->actAs($this->head);
        $this->patchJson("/api/v1/ticket-types/{$type}", ['price' => 1])->assertStatus(409)->assertJsonPath('code', 'price_locked');
    }

    public function test_self_cancellation_is_not_refunded(): void
    {
        $event = $this->approvedPaidEvent();
        $type = $this->ticketType($event, ['quota' => 1]);
        $user = $this->buyer();
        $ticket = $this->paidTicket($user, $event, $type);

        $this->post_($user, "/tickets/{$ticket->id}/cancel")->assertOk()->assertJsonPath('data.status', 'batal')->assertJsonPath('data.qr', null);
        $this->assertDatabaseCount('event_refunds', 0);
        $this->assertSame(50_000, $this->eventBalance($event));
        $this->buy($this->buyer(), $event, $type)->assertCreated();
    }

    public function test_cancelling_the_event_refunds_every_paid_ticket_in_full_by_reversal(): void
    {
        $event = $this->approvedPaidEvent();
        $type = $this->ticketType($event);
        $paid = [$this->buyer(), $this->buyer()];
        $tickets = array_map(fn ($u) => $this->paidTicket($u, $event, $type), $paid);
        $unpaid = $this->buy($this->buyer(), $event, $type)->assertCreated()->json('data.id');

        $this->move($event, 'cancel');

        $this->assertSame('batal', EventRegistration::query()->find($unpaid)->invoice->status->value);
        $refunds = $this->get_($this->treasurer, "/events/{$event}/refunds")->assertOk()->assertJsonCount(2, 'data')->json('data');
        $this->post_($this->treasurer, "/event-refunds/{$refunds[0]['id']}/record", [
            'amount' => 1, 'bank_reference' => 'TRF-0', 'refunded_on' => '2026-12-22',
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_amount');
        foreach ($refunds as $i => $refund) {
            $this->post_($this->treasurer, "/event-refunds/{$refund['id']}/record", ['bank_reference' => "TRF-{$i}", 'refunded_on' => '2026-12-22'])->assertOk();
        }

        $this->assertSame(0, $this->eventBalance($event));
        $this->assertSame('dikembalikan', $tickets[0]->refresh()->status);
        $this->assertDatabaseCount('ledger_entries', 4);
    }

    public function test_a_late_transfer_is_recorded_and_returned(): void
    {
        $event = $this->approvedPaidEvent();
        $type = $this->ticketType($event, ['payment_hours' => 1]);
        $user = $this->buyer();
        $id = $this->buy($user, $event, $type)->assertCreated()->json('data.id');
        $this->later(2);
        $this->artisan('tickets:release-expired');

        $this->upload($user, "/tickets/{$id}/late-payment", ['proof' => $this->image(), 'amount' => 50_000, 'transferred_on' => '2026-12-22'])->assertCreated();
        $payment = EventRegistration::query()->find($id)->invoice->payments()->first();
        $this->verify($this->treasurer, $payment->id)->assertOk();

        $this->assertDatabaseHas('event_refunds', ['registration_id' => $id, 'cause' => 'terlambat', 'status' => 'menunggu']);
        $this->assertSame('batal', EventRegistration::query()->find($id)->status);
    }
}
