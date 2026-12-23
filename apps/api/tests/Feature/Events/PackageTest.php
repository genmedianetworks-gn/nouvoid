<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\EventRegistration;
use Illuminate\Support\Facades\DB;

class PackageTest extends PackageTestCase
{
    public function test_a_free_event_refuses_bundles_in_the_api_and_the_database(): void
    {
        $event = $this->openEvent();
        $this->packageSettings($event)->assertStatus(409)->assertJsonPath('code', 'not_paid_event');

        $this->post_($this->head, "/events/{$event}/ticket-types", [
            'name' => 'Paket', 'price' => 1, 'quota' => 1, 'payment_hours' => 1,
            'sales_start_at' => '2026-12-01T00:00:00+07:00', 'sales_end_at' => '2027-01-09T00:00:00+07:00',
        ])->assertStatus(409);
        $this->assertRejectedByDatabase('jenis tiket hanya untuk event berbayar', fn () => DB::table('ticket_types')->insert([
            'event_id' => $event, 'name' => 'Paket', 'price' => 1, 'quota' => 1, 'payment_hours' => 1,
            'sales_start_at' => now(), 'sales_end_at' => now()->addDay(),
        ]));
        $this->assertRejectedByDatabase('events_package_check', fn () => DB::table('events')->where('id', $event)
            ->update(['package_deadline_at' => now()->addDay()]));
    }

    public function test_a_package_is_one_invoice_and_two_cash_entries(): void
    {
        $package = $this->package();
        $user = $this->buyer();
        $data = $this->buyPackage($user, $package, '2XL')->assertCreated()
            ->assertJsonPath('data.ticket_amount', 50_000)->assertJsonPath('data.goods_amount', 70_000)
            ->assertJsonPath('data.price', 120_000)->assertJsonPath('data.goods_status', 'menunggu')->json('data');
        $this->assertSame(1, DB::table('invoices')->where('purpose', 'tiket_event')->count());
        $this->assertSame([5, 1], $this->stockOf($package['variants']['2XL']));

        $ticket = EventRegistration::query()->find($data['id']);
        $payment = $this->pay($user, $ticket->invoice, [], $this->image())->assertCreated()->json('data.id');
        $this->verify($this->treasurer, $payment)->assertOk();

        $this->assertSame([4, 0], $this->stockOf($package['variants']['2XL']));
        $this->assertDatabaseHas('ledger_entries', ['payment_id' => $payment, 'category' => 'tiket_event', 'amount' => 50_000]);
        $this->assertDatabaseHas('ledger_entries', ['payment_id' => $payment, 'category' => 'merchandise', 'amount' => 70_000]);
        $this->assertSame(120_000, $this->eventBalance($package['event']));
    }

    public function test_the_terms_of_a_cancelled_event_are_shown_before_payment(): void
    {
        $package = $this->package();
        $this->get_($this->buyer(), "/events/{$package['event']}/ticket-types")->assertOk()
            ->assertJsonPath('data.0.items.0.unit_price', 60_000)
            ->assertJsonPath('data.0.package_policy', fn (string $text) => str_contains($text, 'barang'))
            ->assertJsonPath('data.0.package_open', true);
        $this->buyPackage($this->buyer(), $package, data: ['accept_refund_policy' => false])
            ->assertStatus(422)->assertJsonPath('code', 'policy_not_accepted');
    }

    public function test_quota_and_stock_are_held_together_or_not_at_all(): void
    {
        $package = $this->package(['quota' => 1], ['M' => 1, 'L' => 0]);
        $this->buyPackage($this->buyer(), $package, 'L')->assertStatus(409)->assertJsonPath('code', 'out_of_stock');
        $this->assertSame(0, (int) DB::table('ticket_types')->where('id', $package['type'])->value('seats_taken'));
        $this->assertSame(0, DB::table('invoices')->where('purpose', 'tiket_event')->count());

        $this->buyPackage($this->buyer(), $package, 'M')->assertCreated();
        $this->buyPackage($this->buyer(), $package, 'M')->assertStatus(409)->assertJsonPath('code', 'sold_out');
        $this->assertSame([1, 1], $this->stockOf($package['variants']['M']));
    }

    public function test_a_missing_payment_releases_seat_and_stock_together(): void
    {
        $package = $this->package(['quota' => 1, 'payment_hours' => 2], ['M' => 1]);
        $id = $this->buyPackage($this->buyer(), $package)->assertCreated()->json('data.id');
        $this->later(3);
        $this->artisan('tickets:release-expired');

        $this->assertSame('batal', EventRegistration::query()->find($id)->status);
        $this->assertSame([1, 0], $this->stockOf($package['variants']['M']));
        $this->buyPackage($this->buyer(), $package)->assertCreated();
    }

    public function test_a_shop_order_frees_stock_held_by_an_expired_package(): void
    {
        $package = $this->package(['payment_hours' => 2], ['M' => 1]);
        $this->buyPackage($this->buyer(), $package)->assertCreated();
        $this->later(3);
        $this->account($this->chapterA, 'merchandise', 0);
        $rate = $this->post_($this->treasurer, "/organizations/{$this->chapterA->id}/shipping-rates", ['name' => 'Kurir', 'fee' => 0])->json('data.id');

        $this->post_($this->buyer(), '/orders', [
            'items' => [['variant_id' => $package['variants']['M'], 'quantity' => 1]], 'shipping_rate_id' => $rate,
            'recipient_name' => 'Penerima Contoh', 'recipient_phone' => '080000000000', 'address' => 'Jalan Contoh 1',
        ])->assertCreated();
    }

    public function test_size_can_change_until_the_package_deadline_then_locks(): void
    {
        $package = $this->package();
        $user = $this->buyer();
        $ticket = $this->paidPackage($user, $package, 'M');
        $change = fn (string $size) => $this->patch_($user, "/tickets/{$ticket->id}/goods", [
            'goods' => [['bundle_item_id' => $package['item'], 'variant_id' => $package['variants'][$size]]],
        ]);

        $change('2XL')->assertStatus(409)->assertJsonPath('code', 'price_differs');
        $change('L')->assertOk()->assertJsonPath('data.goods.0.size', 'L');
        $this->assertSame([5, 0], $this->stockOf($package['variants']['M']));
        $this->assertSame([4, 0], $this->stockOf($package['variants']['L']));

        $this->travelToWib('2027-01-04 00:00:00');
        $change('M')->assertStatus(409)->assertJsonPath('code', 'size_locked');
    }

    public function test_after_the_deadline_packages_stop_but_plain_tickets_still_sell(): void
    {
        $package = $this->package();
        $plain = $this->ticketType($package['event'], ['name' => 'Tiket saja']);
        $this->travelToWib('2027-01-04 00:00:00');

        $this->buyPackage($this->buyer(), $package)->assertStatus(409)->assertJsonPath('code', 'package_closed');
        $this->buy($this->buyer(), $package['event'], $plain)->assertCreated()->assertJsonPath('data.goods', []);
        $this->packageSettings($package['event'], ['package_deadline_at' => '2027-01-08T00:00:00+07:00'])
            ->assertStatus(409)->assertJsonPath('code', 'deadline_passed');
    }

    public function test_the_vendor_recap_matches_paid_packages(): void
    {
        $package = $this->package();
        $this->paidPackage($this->buyer(), $package, 'M');
        $this->paidPackage($this->buyer(), $package, 'M');
        $this->paidPackage($this->buyer(), $package, 'L');
        $this->buyPackage($this->buyer(), $package, 'L')->assertCreated();

        $rows = collect($this->get_($this->treasurer, "/events/{$package['event']}/size-recap")->assertOk()
            ->assertJsonPath('final', false)->json('data'))->keyBy('size');
        $this->assertSame([2, 0], [$rows['M']['paid'], $rows['M']['waiting']]);
        $this->assertSame([1, 1], [$rows['L']['paid'], $rows['L']['waiting']]);
        $this->get_($this->buyer(), "/events/{$package['event']}/size-recap")->assertForbidden();
    }

    public function test_cancelling_the_event_returns_only_the_ticket_part(): void
    {
        $package = $this->package();
        $ticket = $this->paidPackage($this->buyer(), $package);
        $this->move($package['event'], 'cancel');

        $refund = $this->get_($this->treasurer, "/events/{$package['event']}/refunds")->assertOk()
            ->assertJsonPath('data.0.amount', 50_000)->json('data.0.id');
        $this->post_($this->treasurer, "/event-refunds/{$refund}/record", ['bank_reference' => 'TRF-1', 'refunded_on' => '2026-12-22'])->assertOk();

        $this->assertSame(60_000, $this->eventBalance($package['event']));
        $this->assertSame([4, 0], $this->stockOf($package['variants']['M']));
        $this->assertSame('dikembalikan', $ticket->refresh()->status);
        $this->post_($this->treasurer, "/tickets/{$ticket->id}/goods/hand-over", ['status' => 'diambil'])
            ->assertOk()->assertJsonPath('data.goods_status', 'diambil');
    }

    public function test_a_proof_waiting_at_cancellation_keeps_the_goods_when_the_money_arrived(): void
    {
        $package = $this->package();
        $user = $this->buyer();
        $id = $this->buyPackage($user, $package)->assertCreated()->json('data.id');
        $invoice = EventRegistration::query()->find($id)->invoice;
        $payment = $this->pay($user, $invoice, [], $this->image())->assertCreated()->json('data.id');
        $this->move($package['event'], 'cancel');
        $this->assertSame([5, 1], $this->stockOf($package['variants']['M']));

        $this->verify($this->treasurer, $payment)->assertOk();
        $this->assertSame([4, 0], $this->stockOf($package['variants']['M']));
        $this->assertDatabaseHas('event_refunds', ['payment_id' => $payment, 'amount' => 50_000]);
        $this->assertDatabaseHas('ledger_entries', ['payment_id' => $payment, 'category' => 'merchandise', 'amount' => 60_000]);
    }

    public function test_self_cancellation_keeps_the_goods_and_frees_the_seat(): void
    {
        $package = $this->package(['quota' => 1]);
        $user = $this->buyer();
        $ticket = $this->paidPackage($user, $package);
        $this->post_($user, "/tickets/{$ticket->id}/cancel")->assertOk()->assertJsonPath('data.status', 'batal');

        $this->assertSame([4, 0], $this->stockOf($package['variants']['M']));
        $this->assertDatabaseCount('event_refunds', 0);
        $this->buyPackage($this->buyer(), $package)->assertCreated();
    }

    public function test_a_late_transfer_is_returned_in_full_without_goods(): void
    {
        $package = $this->package(['payment_hours' => 1]);
        $user = $this->buyer();
        $id = $this->buyPackage($user, $package)->assertCreated()->json('data.id');
        $this->later(2);
        $this->artisan('tickets:release-expired');
        $this->upload($user, "/tickets/{$id}/late-payment", ['proof' => $this->image(), 'amount' => 110_000, 'transferred_on' => '2026-12-22'])->assertCreated();
        $payment = EventRegistration::query()->find($id)->invoice->payments()->first();
        $this->verify($this->treasurer, $payment->id)->assertOk();

        $this->assertDatabaseHas('event_refunds', ['registration_id' => $id, 'amount' => 110_000]);
        $this->assertDatabaseMissing('ledger_entries', ['payment_id' => $payment->id, 'category' => 'merchandise']);
        $this->assertSame([5, 0], $this->stockOf($package['variants']['M']));
    }

    public function test_goods_are_collected_at_check_in(): void
    {
        $package = $this->package();
        $user = $this->buyer();
        $ticket = $this->paidPackage($user, $package);
        $this->move($package['event'], 'start');
        $this->checkIn($package['event'], ['registration_id' => $ticket->id])->assertOk()
            ->assertJsonPath('data.goods_status', 'diambil')->assertJsonPath('data.goods.0.size', 'M');
        $this->get_($user, "/tickets/{$ticket->id}")->assertJsonPath('data.goods_status', 'diambil');
    }

    public function test_delivery_needs_an_address_and_a_tracking_number(): void
    {
        $package = $this->package(settings: ['handover' => 'kirim', 'shipping_fee' => 15_000]);
        $this->buyPackage($this->buyer(), $package)->assertStatus(422)->assertJsonPath('code', 'address_required');

        $user = $this->buyer();
        $ticket = $this->paidPackage($user, $package, data: [
            'recipient_name' => 'Penerima Contoh', 'recipient_phone' => '080000000000', 'address' => 'Jalan Contoh 1',
        ]);
        $this->assertSame(125_000, $ticket->price);
        $this->assertDatabaseHas('ledger_entries', ['registration_id' => $ticket->id, 'category' => 'merchandise', 'amount' => 75_000]);
        $this->move($package['event'], 'start');
        $this->checkIn($package['event'], ['registration_id' => $ticket->id])->assertJsonPath('data.goods_status', 'menunggu');

        $send = fn (array $data) => $this->post_($this->treasurer, "/tickets/{$ticket->id}/goods/hand-over", $data);
        $send(['status' => 'diambil'])->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
        $send(['status' => 'dikirim'])->assertStatus(422)->assertJsonPath('code', 'tracking_required');
        $send(['status' => 'dikirim', 'courier' => 'Kurir', 'tracking_number' => 'RESI-1'])->assertOk()->assertJsonPath('data.goods_status', 'dikirim');

        // Alamat hanya untuk pembeli, ketua panitia, dan penjual.
        $seksi = $this->appoint($package['event'], 'seksi');
        $this->get_($seksi, "/events/{$package['event']}/tickets")->assertOk()->assertJsonPath('data.0.recipient', null);
        $this->get_($this->treasurer, "/events/{$package['event']}/tickets")->assertJsonPath('data.0.recipient.address', 'Jalan Contoh 1');
    }

    public function test_unpaid_goods_cannot_be_handed_over(): void
    {
        $package = $this->package();
        $id = $this->buyPackage($this->buyer(), $package)->assertCreated()->json('data.id');
        $this->post_($this->treasurer, "/tickets/{$id}/goods/hand-over", ['status' => 'diambil'])
            ->assertStatus(409)->assertJsonPath('code', 'ticket_not_paid');
    }

    public function test_bundle_items_lock_after_the_first_buyer_and_the_variant_stays_on_record(): void
    {
        $package = $this->package();
        $this->buyPackage($this->buyer(), $package)->assertCreated();
        [$other] = $this->shirt();
        $this->bundle($package['type'], $other)->assertStatus(409)->assertJsonPath('code', 'bundle_locked');
        $this->actAs($this->treasurer);
        $this->deleteJson("/api/v1/variants/{$package['variants']['M']}")->assertSuccessful();
        $this->assertDatabaseHas('product_variants', ['id' => $package['variants']['M'], 'is_active' => false]);
    }

    public function test_the_report_separates_package_goods_from_tickets(): void
    {
        $package = $this->package();
        $this->paidPackage($this->buyer(), $package, 'M');
        $this->paidPackage($this->buyer(), $package, '2XL');
        $this->move($package['event'], 'start', 'finish');

        $this->draftReport($package['event'])->assertCreated()
            ->assertJsonPath('data.content.tickets.value', 100_000)->assertJsonPath('data.content.tickets.sold', 2)
            ->assertJsonPath('data.content.bundles.sold', 2)->assertJsonPath('data.content.bundles.goods_value', 130_000)
            ->assertJsonPath('data.content.bundles.rows.0.quantity', 1)
            ->assertJsonPath('data.content.summary.income', 230_000);
    }
}
