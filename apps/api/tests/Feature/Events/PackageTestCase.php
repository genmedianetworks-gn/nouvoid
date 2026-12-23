<?php

namespace Tests\Feature\Events;

use App\Models\User;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Events\Models\EventRegistration;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/** Event chapter A berbayar dengan paket tiket dan kaus. Bendahara juga penjual merchandise. */
abstract class PackageTestCase extends PaidTestCase
{
    private int $sku = 0;

    /** @return array{int, array<string, int>} id produk dan id varian per ukuran */
    protected function shirt(array $sizes = ['M' => 5, 'L' => 5, '2XL' => 5], array $data = []): array
    {
        $product = $this->post_($this->treasurer, "/organizations/{$this->chapterA->id}/products", $data + [
            'name' => 'Kaus Event Contoh', 'base_price' => 80_000, 'mode' => 'stok', 'status' => 'aktif',
            'size_surcharges' => ['2XL' => 10_000],
        ])->assertCreated()->json('data.id');
        $variants = [];
        foreach ($sizes as $size => $stock) {
            $this->sku++;
            $variants[$size] = $this->post_($this->treasurer, "/products/{$product}/variants", [
                'sku' => "PKT-{$this->sku}", 'size' => $size, 'stock' => $stock,
            ])->assertCreated()->json('data.id');
        }

        return [$product, $variants];
    }

    protected function patch_(User $user, string $path, array $data): TestResponse
    {
        $this->actAs($user);

        return $this->patchJson("/api/v1{$path}", $data);
    }

    protected function put_(User $user, string $path, array $data): TestResponse
    {
        $this->actAs($user);

        return $this->putJson("/api/v1{$path}", $data);
    }

    protected function packageSettings(int $event, array $data = [], ?User $by = null): TestResponse
    {
        return $this->patch_($by ?? $this->head, "/events/{$event}/package-settings", $data + [
            'package_deadline_at' => '2027-01-03T23:59:00+07:00', 'handover' => 'ambil', 'shipping_fee' => 0,
        ]);
    }

    protected function bundle(int $type, int $product, int $price = 60_000, array $data = []): TestResponse
    {
        return $this->put_($this->head, "/ticket-types/{$type}/bundle-items", ['items' => [
            $data + ['product_id' => $product, 'quantity' => 1, 'unit_price' => $price],
        ]]);
    }

    /**
     * Event, jenis tiket paket Rp50.000 + kaus Rp60.000, sudah dibuka.
     *
     * @return array{event: int, type: int, item: int, variants: array<string, int>}
     */
    protected function package(array $type = [], array $sizes = ['M' => 5, 'L' => 5, '2XL' => 5], array $settings = []): array
    {
        $event = $this->approvedPaidEvent();
        $this->packageSettings($event, $settings)->assertOk();
        [$product, $variants] = $this->shirt($sizes);
        $typeId = $this->ticketType($event, $type + ['name' => 'Paket Kaus'], open: false);
        $item = $this->bundle($typeId, $product)->assertOk()->json('data.items.0.id');
        $this->post_($this->head, "/ticket-types/{$typeId}/open")->assertOk();

        return ['event' => $event, 'type' => $typeId, 'item' => $item, 'variants' => $variants];
    }

    protected function buyPackage(User $user, array $package, string $size = 'M', array $data = [], ?string $key = null): TestResponse
    {
        return $this->buy($user, $package['event'], $package['type'], $key, $data + [
            'goods' => [['bundle_item_id' => $package['item'], 'variant_id' => $package['variants'][$size]]],
        ]);
    }

    protected function paidPackage(User $user, array $package, string $size = 'M', array $data = []): EventRegistration
    {
        $id = $this->buyPackage($user, $package, $size, $data)->assertCreated()->json('data.id');
        $ticket = EventRegistration::query()->findOrFail($id);
        $payment = $this->pay($user, $ticket->invoice, [], $this->image())->assertCreated()->json('data.id');
        $this->verify($this->treasurer, $payment)->assertOk();

        return $ticket->refresh();
    }

    protected function travelToWib(string $time): void
    {
        Carbon::setTestNow($time.' Asia/Jakarta');
    }

    protected function stockOf(int $variant): array
    {
        $row = ProductVariant::query()->findOrFail($variant);

        return [$row->stock, $row->reserved];
    }
}
