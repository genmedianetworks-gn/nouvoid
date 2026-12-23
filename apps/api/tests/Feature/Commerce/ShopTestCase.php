<?php

namespace Tests\Feature\Commerce;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\ProductVariant;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finance\CashTestCase;

/** Chapter A berjualan dengan kas merchandise dan ongkir sendiri. */
abstract class ShopTestCase extends CashTestCase
{
    protected User $treasurer;

    protected User $head;

    protected int $rate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account($this->chapterA, 'merchandise', 0);
        [$this->head, $this->treasurer] = $this->board($this->chapterA, 2);
        $this->rate = $this->post_($this->treasurer, "/organizations/{$this->chapterA->id}/shipping-rates",
            ['name' => 'Kurir contoh', 'fee' => 10_000])->assertCreated()->json('data.id');
    }

    /** @return array{int, int} id produk aktif dan id variannya */
    protected function product(array $data = [], array $variant = []): array
    {
        static $sku = 0;
        $sku++;
        $product = $this->post_($this->treasurer, "/organizations/{$this->chapterA->id}/products", $data + [
            'name' => 'Kaus Contoh', 'base_price' => 100_000, 'mode' => 'stok', 'status' => 'aktif',
        ])->assertCreated()->json('data.id');
        $variantId = $this->post_($this->treasurer, "/products/{$product}/variants", $variant + ['sku' => "UJI-{$sku}", 'stock' => 5])
            ->assertCreated()->json('data.id');

        return [$product, $variantId];
    }

    protected function order(User $buyer, int $variant, int $quantity = 1, array $data = [], ?string $key = null): TestResponse
    {
        return $this->post_($buyer, '/orders', $data + [
            'items' => [['variant_id' => $variant, 'quantity' => $quantity]], 'shipping_rate_id' => $this->rate,
            'recipient_name' => 'Penerima Contoh', 'recipient_phone' => '080000000000', 'address' => 'Jalan Contoh Nomor 1',
        ], $key);
    }

    protected function placed(User $buyer, int $variant, int $quantity = 1): Order
    {
        return Order::query()->findOrFail($this->order($buyer, $variant, $quantity)->assertCreated()->json('data.id'));
    }

    protected function variant(int $id): ProductVariant
    {
        return ProductVariant::query()->findOrFail($id);
    }

    /** Pembeli membayar lalu bendahara memverifikasi. */
    protected function paid(User $buyer, int $variant, int $quantity = 1): Order
    {
        $order = $this->placed($buyer, $variant, $quantity);
        $payment = $this->pay($buyer, $order->invoice)->assertCreated()->json('data.id');
        $this->verify($this->treasurer, $payment)->assertOk();

        return $order->refresh();
    }
}
