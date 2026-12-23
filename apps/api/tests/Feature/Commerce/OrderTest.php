<?php

namespace Tests\Feature\Commerce;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Finance\Models\LedgerEntry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class OrderTest extends ShopTestCase
{
    public function test_an_order_holds_stock_and_is_billed_to_the_seller_only(): void
    {
        [, $variant] = $this->product();
        $buyer = User::factory()->create();

        $data = $this->order($buyer, $variant, 2)->assertCreated()
            ->assertJsonPath('data.status', 'menunggu_bayar')->assertJsonPath('data.total', 210_000)->json('data');

        $this->assertSame([5, 2], [$this->variant($variant)->stock, $this->variant($variant)->reserved]);
        $order = Order::query()->findOrFail($data['id']);
        $this->assertSame($this->chapterA->id, $order->invoice->organization_id);
        $this->assertSame($this->cash($this->chapterA, 'merchandise')->id, $order->invoice->financial_account_id);
        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_orders_cannot_take_more_than_the_stock_or_the_preorder_limit(): void
    {
        [, $stock] = $this->product(variant: ['stock' => 1]);
        [, $preorder] = $this->product(['mode' => 'preorder', 'preorder_closes_at' => '2026-12-30', 'preorder_quota' => 3]);
        $buyer = User::factory()->create();

        $this->order($buyer, $stock, 2)->assertStatus(409)->assertJsonPath('code', 'out_of_stock');
        $this->order($buyer, $preorder, 3)->assertCreated();
        $this->order(User::factory()->create(), $preorder)->assertStatus(409)->assertJsonPath('code', 'preorder_full');
        $this->later(24 * 10);
        $this->order(User::factory()->create(), $preorder)->assertStatus(409)->assertJsonPath('code', 'preorder_closed');
        $this->assertSame(0, $this->variant($preorder)->reserved);
    }

    public function test_later_price_changes_do_not_touch_existing_orders(): void
    {
        [$product, $variant] = $this->product();
        $order = $this->placed(User::factory()->create(), $variant);

        $this->actAs($this->treasurer);
        $this->patchJson("/api/v1/products/{$product}", ['base_price' => 500_000, 'name' => 'Ganti nama'])->assertOk();

        $this->assertSame(110_000, $order->fresh()->total);
        $this->assertSame([100_000, 'Kaus Contoh'], [$order->items()->first()->unit_price, $order->items()->first()->product_name]);
        $this->assertThrows(fn () => DB::transaction(fn () => DB::table('order_items')->update(['unit_price' => 1])), QueryException::class);
    }

    public function test_the_same_key_creates_one_order_and_unpaid_orders_are_limited(): void
    {
        [, $variant] = $this->product(variant: ['stock' => 20]);
        $buyer = User::factory()->create();

        $first = $this->order($buyer, $variant, key: 'sama')->assertCreated()->json('data.id');
        $this->order($buyer, $variant, key: 'sama')->assertOk()->assertJsonPath('data.id', $first);
        $this->order($buyer, $variant)->assertCreated();
        $this->order($buyer, $variant)->assertCreated();
        $this->order($buyer, $variant)->assertStatus(409)->assertJsonPath('code', 'too_many_unpaid_orders');
        $this->order(User::factory()->create(), $variant, 11)->assertStatus(422)->assertJsonPath('code', 'quantity_too_large');
        $this->order(User::factory()->unverified()->create(), $variant)->assertForbidden();
    }

    public function test_only_the_seller_treasurer_verifies_and_payment_posts_to_merchandise_cash(): void
    {
        [, $variant] = $this->product();
        $buyer = User::factory()->create();
        $order = $this->placed($buyer, $variant, 2);
        $payment = $this->pay($buyer, $order->invoice)->assertCreated()->json('data.id');

        foreach ([$buyer, $this->head, $this->officer($this->chapterB, 'bendahara_chapter'), $this->officer($this->west, 'bendahara_regional')] as $user) {
            $this->assertContains($this->verify($user, $payment)->status(), [403, 404]);
        }
        $this->assertSame([], $this->get_($this->head, '/payments/pending')->assertOk()->json('data'));
        $this->assertSame('menunggu_bayar', $order->fresh()->status);
        $this->assertSame(0, LedgerEntry::query()->count());

        $this->verify($this->treasurer, $payment)->assertOk();

        $this->assertSame('dibayar', $order->fresh()->status);
        $this->assertSame([3, 0], [$this->variant($variant)->stock, $this->variant($variant)->reserved]);
        $this->assertSame(210_000, $this->balance($this->chapterA, 'merchandise'));
        // Kas umum tidak tersentuh.
        $this->assertSame($this->openingBalance, $this->balance($this->chapterA));
    }

    public function test_the_address_is_hidden_from_everyone_but_buyer_and_seller(): void
    {
        [, $variant] = $this->product();
        $buyer = User::factory()->create();
        $order = $this->placed($buyer, $variant);

        foreach ([User::factory()->create(), $this->officer($this->chapterB, 'bendahara_chapter'), $this->officer($this->national, 'ketua_pusat')] as $user) {
            $this->get_($user, "/orders/{$order->id}")->assertNotFound();
            $this->assertStringNotContainsString('Jalan Contoh', $this->get_($user, '/me/orders')->getContent());
        }
        $this->get_($this->officer($this->chapterB, 'ketua_chapter'), "/organizations/{$this->chapterA->id}/orders")->assertForbidden();
        $this->get_($buyer, "/orders/{$order->id}")->assertOk()->assertJsonPath('data.recipient.address', 'Jalan Contoh Nomor 1');
        $this->get_($this->treasurer, "/organizations/{$this->chapterA->id}/orders")->assertOk()
            ->assertJsonPath('data.0.recipient.address', 'Jalan Contoh Nomor 1');
        $this->assertStringNotContainsString('Jalan Contoh', (string) DB::table('audit_logs')->get()->toJson());
    }

    public function test_buyers_can_cancel_only_unpaid_orders(): void
    {
        [, $variant] = $this->product();
        $buyer = User::factory()->create();
        $order = $this->placed($buyer, $variant, 2);

        $this->post_($buyer, "/orders/{$order->id}/cancel")->assertOk()->assertJsonPath('data.status', 'batal');
        $this->assertSame([5, 0], [$this->variant($variant)->stock, $this->variant($variant)->reserved]);
        $this->assertSame('batal', $order->invoice->fresh()->status->value);

        $paid = $this->paid($buyer, $variant);
        $this->post_($buyer, "/orders/{$paid->id}/cancel")->assertStatus(409);
    }

    public function test_an_unpaid_order_expires_and_returns_its_stock(): void
    {
        [, $variant] = $this->product(variant: ['stock' => 1]);
        $order = $this->placed(User::factory()->create(), $variant);
        $this->later(23);
        $this->artisan('orders:release-expired')->assertSuccessful();
        $this->assertSame('menunggu_bayar', $order->fresh()->status);

        $this->later(2);
        // Tanpa scheduler pun pembeli berikutnya mendapat stoknya.
        $this->order(User::factory()->create(), $variant)->assertCreated();

        $this->assertSame('batal', $order->fresh()->status);
        $this->assertSame('kedaluwarsa', $order->invoice->fresh()->status->value);
        $this->assertSame([1, 1], [$this->variant($variant)->stock, $this->variant($variant)->reserved]);
    }

    public function test_a_proof_sent_in_time_keeps_the_hold_until_it_is_decided(): void
    {
        [, $variant] = $this->product();
        $buyer = User::factory()->create();
        $order = $this->placed($buyer, $variant);
        $payment = $this->pay($buyer, $order->invoice)->assertCreated()->json('data.id');

        $this->later(30);
        $this->artisan('orders:release-expired')->assertSuccessful();
        $this->assertSame('menunggu_bayar', $order->fresh()->status);

        $this->reject($this->treasurer, $payment)->assertOk();
        $this->assertSame('batal', $order->fresh()->status);
        $this->assertSame(0, $this->variant($variant)->reserved);
    }

    public function test_a_late_payment_is_refunded_without_reviving_the_order_or_touching_stock(): void
    {
        [, $variant] = $this->product();
        $buyer = User::factory()->create();
        $order = $this->placed($buyer, $variant, 2);
        $this->later(25);
        $this->artisan('orders:release-expired')->assertSuccessful();

        $this->pay($buyer, $order->invoice->fresh())->assertStatus(409);
        $this->actAs($buyer);
        $this->post("/api/v1/orders/{$order->id}/late-payment",
            ['proof' => $this->proof(9), 'amount' => $order->total, 'transferred_on' => '2026-12-22'],
            ['Accept' => 'application/json'])->assertCreated();
        $payment = (int) DB::table('payments')->value('id');
        $this->verify($this->treasurer, $payment)->assertStatus(409);

        $refund = $this->post_($this->treasurer, "/payments/{$payment}/confirm-late")->assertOk()->json('data.id');
        $this->assertSame(210_000, $this->balance($this->chapterA, 'merchandise'));
        $this->post_($this->head, "/order-refunds/{$refund}/record", ['bank_reference' => 'BALIK-1', 'refunded_on' => '2026-12-23'])
            ->assertForbidden();
        $this->post_($this->treasurer, "/order-refunds/{$refund}/record", ['bank_reference' => 'BALIK-1', 'refunded_on' => '2026-12-23'])
            ->assertOk()->assertJsonPath('data.status', 'dikembalikan');
        $this->post_($this->treasurer, "/order-refunds/{$refund}/record", ['bank_reference' => 'BALIK-2', 'refunded_on' => '2026-12-23'])
            ->assertStatus(409);

        $this->assertSame(0, $this->balance($this->chapterA, 'merchandise'));
        $this->assertSame(['pembayaran', 'pembalik'], LedgerEntry::query()->orderBy('id')->pluck('kind')->all());
        $this->assertSame('batal', $order->fresh()->status);
        $this->assertSame([5, 0], [$this->variant($variant)->stock, $this->variant($variant)->reserved]);
    }

    public function test_the_seller_cancels_a_paid_order_with_a_refund(): void
    {
        [, $variant] = $this->product();
        $order = $this->paid(User::factory()->create(), $variant, 2);

        $this->post_($this->treasurer, "/orders/{$order->id}/cancel-by-seller", ['reason' => 'Bahan habis.'])->assertOk();

        $this->assertSame([5, 0], [$this->variant($variant)->stock, $this->variant($variant)->reserved]);
        $this->assertSame(210_000, (int) DB::table('order_refunds')->where('status', 'menunggu')->value('amount'));
    }

    public function test_a_payment_entry_still_cannot_be_reversed_by_hand(): void
    {
        [, $variant] = $this->product();
        $this->paid(User::factory()->create(), $variant);
        $entry = LedgerEntry::query()->sole();

        $this->post_($this->treasurer, "/ledger-entries/{$entry->id}/reversals", ['amount' => $entry->amount, 'reason' => 'Coba.'])
            ->assertStatus(422)->assertJsonPath('code', 'payment_not_reversible');
        $this->assertThrows(fn () => DB::transaction(fn () => LedgerEntry::query()->create([
            'organization_id' => $entry->organization_id, 'financial_account_id' => $entry->financial_account_id,
            'entry_date' => '2026-12-22', 'direction' => 'keluar', 'amount' => $entry->amount, 'kind' => 'pembalik',
            'category' => 'x', 'description' => 'x', 'reverses_entry_id' => $entry->id, 'reason' => 'x',
        ])), QueryException::class);
    }

    public function test_statuses_move_one_step_at_a_time_with_several_shipments(): void
    {
        [, $variant] = $this->product();
        $buyer = User::factory()->create();
        $order = $this->paid($buyer, $variant, 2);
        $ship = fn () => $this->post_($this->treasurer, "/orders/{$order->id}/shipments", ['courier' => 'Kurir contoh']);

        $ship()->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
        $this->post_($this->treasurer, "/orders/{$order->id}/complete")->assertStatus(409);
        $this->assertThrows(fn () => DB::transaction(fn () => Order::query()->whereKey($order->id)->update(['status' => 'selesai'])), QueryException::class);
        $this->post_($buyer, "/orders/{$order->id}/process")->assertForbidden();
        $this->post_($this->treasurer, "/orders/{$order->id}/process")->assertOk()->assertJsonPath('data.status', 'diproses');

        $first = $ship()->assertCreated()->json('data.id');
        $second = $ship()->assertCreated()->json('data.id');
        $this->actAs($this->treasurer);
        $this->patchJson("/api/v1/shipments/{$first}", ['status' => 'dikirim'])->assertStatus(422)->assertJsonPath('code', 'tracking_required');
        $this->patchJson("/api/v1/shipments/{$first}", ['status' => 'diterima', 'tracking_number' => 'RESI-1'])->assertStatus(409);
        $this->patchJson("/api/v1/shipments/{$first}", ['status' => 'dikirim', 'tracking_number' => 'RESI-1'])->assertOk();
        $this->assertSame('dikirim', $order->fresh()->status);
        $this->post_($buyer, "/orders/{$order->id}/complete")->assertStatus(409)->assertJsonPath('code', 'shipment_not_sent');
        $this->actAs($this->treasurer);
        $this->patchJson("/api/v1/shipments/{$second}", ['status' => 'dikirim', 'tracking_number' => 'RESI-2'])->assertOk();

        $this->post_($buyer, "/orders/{$order->id}/complete")->assertOk()->assertJsonPath('data.status', 'selesai')
            ->assertJsonPath('data.shipments.0.tracking_number', 'RESI-1')->assertJsonPath('data.shipments.1.tracking_number', 'RESI-2');
    }
}
