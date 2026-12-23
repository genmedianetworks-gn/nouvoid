<?php

namespace Tests\Feature\Commerce;

use App\Models\User;

class CatalogTest extends ShopTestCase
{
    public function test_permitted_officers_create_stock_and_preorder_products(): void
    {
        $this->product();
        $this->product(['mode' => 'preorder', 'preorder_closes_at' => '2027-01-31', 'preorder_quota' => 10]);
        $this->post_($this->head, "/organizations/{$this->chapterA->id}/products",
            ['name' => 'Stiker', 'base_price' => 5_000, 'mode' => 'stok'])->assertCreated();
        $this->post_($this->treasurer, "/organizations/{$this->chapterA->id}/products",
            ['name' => 'Tanpa tanggal', 'base_price' => 5_000, 'mode' => 'preorder'])->assertStatus(422)
            ->assertJsonPath('code', 'preorder_date_required');
    }

    public function test_others_cannot_sell_for_an_organization(): void
    {
        [$product, $variant] = $this->product();
        $member = $this->member()->user;
        $neighbour = $this->officer($this->chapterB, 'bendahara_chapter');
        $data = ['name' => 'Tiruan', 'base_price' => 5_000, 'mode' => 'stok'];

        foreach ([$member, $neighbour, User::factory()->create()] as $user) {
            $this->post_($user, "/organizations/{$this->chapterA->id}/products", $data)->assertForbidden();
            $this->actAs($user);
            $this->patchJson("/api/v1/products/{$product}", ['base_price' => 1])->assertForbidden();
            $this->patchJson("/api/v1/variants/{$variant}", ['stock' => 999])->assertForbidden();
            $this->deleteJson("/api/v1/products/{$product}")->assertForbidden();
        }
        $this->assertSame(5, $this->variant($variant)->stock);
    }

    public function test_variant_prices_for_sizes_are_computed_by_the_server(): void
    {
        [$product] = $this->product(['size_surcharges' => ['2XL' => 10_000], 'long_sleeve_surcharge' => 15_000]);

        $this->post_($this->treasurer, "/products/{$product}/variants",
            ['sku' => 'BESAR', 'size' => '2XL', 'sleeve' => 'panjang', 'price_delta' => -90_000, 'stock' => 1])
            ->assertCreated()->assertJsonPath('data.price', 125_000);
        $this->post_($this->treasurer, "/products/{$product}/variants", ['sku' => 'besar'])
            ->assertStatus(409)->assertJsonPath('code', 'sku_taken');
    }

    public function test_visibility_and_drafts_limit_who_sees_a_product(): void
    {
        [$public] = $this->product();
        [$chapterOnly, $variant] = $this->product(['visibility' => 'chapter']);
        [$draft] = $this->product(['status' => 'draf']);
        $own = $this->member($this->chapterA)->user;
        $other = $this->member($this->chapterB)->user;

        $ids = fn () => collect($this->getJson('/api/v1/products')->assertOk()->json('data'))->pluck('id')->all();
        $this->app['auth']->forgetGuards();
        $this->assertSame([$public], $ids());
        $this->getJson("/api/v1/products/{$chapterOnly}")->assertNotFound();
        $this->getJson("/api/v1/products/{$draft}")->assertNotFound();

        $this->actAs($own);
        $this->assertEqualsCanonicalizing([$public, $chapterOnly], $ids());
        $this->actAs($other);
        $this->assertSame([$public], $ids());
        $this->get_($other, "/products/{$chapterOnly}")->assertNotFound();
        $this->order($other, $variant)->assertStatus(409)->assertJsonPath('code', 'product_not_available');
    }
}
