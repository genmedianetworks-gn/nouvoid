<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Produk, varian, dan tarif kirim milik organisasi penjual. Terpisah dari listing antaranggota. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->string('organization_type', 16);
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->bigInteger('base_price');
            $table->string('mode', 8);
            $table->timestampTz('preorder_closes_at')->nullable();
            $table->integer('preorder_quota')->nullable();
            // Tambahan harga per ukuran di atas XL, misalnya {"2XL": 10000}.
            $table->jsonb('size_surcharges')->default('{}');
            $table->bigInteger('long_sleeve_surcharge')->default(0);
            $table->string('visibility', 8)->default('publik');
            $table->string('status', 12)->default('draf');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->foreign(['organization_id', 'organization_type'], 'products_organization_foreign')
                ->references(['id', 'type'])->on('organizations')->restrictOnDelete();
            $table->unique(['id', 'organization_id']);
        });
        $this->check('products', 'value', "base_price > 0 and long_sleeve_surcharge >= 0 and (preorder_quota is null or preorder_quota > 0)
            and mode in ('stok', 'preorder') and (mode = 'preorder') = (preorder_closes_at is not null)
            and status in ('draf', 'aktif', 'diarsipkan') and visibility in ('publik', 'anggota', 'chapter')
            and (visibility <> 'chapter' or organization_type = 'chapter')");

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->index()->constrained()->restrictOnDelete();
            $table->string('sku', 40);
            $table->string('size', 8)->nullable();
            $table->string('sleeve', 8)->nullable();
            $table->string('color', 40)->nullable();
            $table->integer('stock')->default(0);
            $table->integer('reserved')->default(0);
            $table->bigInteger('price_delta')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
        $this->check('product_variants', 'stock', 'stock >= 0 and reserved >= 0 and reserved <= stock');
        $this->check('product_variants', 'attributes', "(size is null or size in ('XS', 'S', 'M', 'L', 'XL', '2XL', '3XL', '4XL', '5XL'))
            and (sleeve is null or sleeve in ('pendek', 'panjang'))");
        DB::statement('create unique index product_variants_sku_unique on product_variants (lower(sku))');

        Schema::create('shipping_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->bigInteger('fee');
            $table->boolean('is_pickup')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
        $this->check('shipping_rates', 'fee', 'fee >= 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('shipping_rates');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('products');
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
