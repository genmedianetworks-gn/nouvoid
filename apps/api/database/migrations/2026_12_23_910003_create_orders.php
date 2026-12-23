<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Pesanan merchandise, barisnya, dan pengirimannya. Lompatan status ditolak database. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create sequence if not exists order_number_seq');

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->foreignId('buyer_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->foreignId('seller_organization_id')->index()->constrained('organizations')->restrictOnDelete();
            $table->string('status', 16)->default('menunggu_bayar');
            $table->bigInteger('subtotal');
            $table->bigInteger('shipping_fee');
            $table->string('shipping_name', 100);
            $table->boolean('is_pickup');
            // Ruang komponen pajak. Perlakuannya belum diputuskan: selalu kosong dan tidak masuk total.
            $table->bigInteger('tax_amount')->nullable();
            $table->bigInteger('total');
            $table->string('recipient_name', 150);
            $table->string('recipient_phone', 20);
            $table->string('address', 500)->nullable();
            $table->timestampTz('hold_expires_at');
            $table->foreignId('invoice_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->string('idempotency_key', 100);
            $table->char('request_fingerprint', 64);
            $table->timestampsTz();

            $table->unique(['buyer_user_id', 'idempotency_key']);
        });
        DB::statement('alter sequence order_number_seq owned by orders.id');
        $this->check('orders', 'amounts', 'subtotal > 0 and shipping_fee >= 0 and total = subtotal + shipping_fee and (tax_amount is null or tax_amount >= 0)');
        $this->check('orders', 'status', "status in ('menunggu_bayar', 'dibayar', 'diproses', 'dikirim', 'selesai', 'batal')");
        $this->check('orders', 'address', 'is_pickup or address is not null');

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('product_variant_id')->index()->constrained()->restrictOnDelete();
            // Salinan saat membeli; perubahan produk tidak menyentuh pesanan lama.
            $table->string('product_name', 150);
            $table->string('sku', 40);
            $table->string('size', 8)->nullable();
            $table->string('sleeve', 8)->nullable();
            $table->string('color', 40)->nullable();
            $table->bigInteger('unit_price');
            $table->integer('quantity');
            $table->bigInteger('line_total');

            $table->unique(['order_id', 'product_variant_id']);
        });
        $this->check('order_items', 'amounts', 'unit_price > 0 and quantity > 0 and line_total = unit_price * quantity');

        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->index()->constrained()->restrictOnDelete();
            $table->string('courier', 60);
            $table->string('tracking_number', 64)->nullable();
            $table->string('status', 12)->default('disiapkan');
            $table->date('shipped_on')->nullable();
            $table->date('received_on')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        $this->check('shipments', 'status', "status in ('disiapkan', 'dikirim', 'diterima')
            and (status = 'disiapkan' or shipped_on is not null) and (status = 'diterima') = (received_on is not null)");

        DB::unprepared(<<<'SQL'
            create or replace function orders_guard() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'pesanan tidak boleh dihapus';
                end if;
                if tg_op = 'INSERT' then
                    if new.status <> 'menunggu_bayar' then
                        raise exception 'pesanan baru harus menunggu bayar';
                    end if;
                    return new;
                end if;
                if row(new.number, new.buyer_user_id, new.seller_organization_id, new.subtotal, new.shipping_fee, new.shipping_name,
                        new.is_pickup, new.tax_amount, new.total, new.recipient_name, new.recipient_phone, new.address,
                        new.hold_expires_at, new.idempotency_key, new.request_fingerprint)
                    is distinct from
                   row(old.number, old.buyer_user_id, old.seller_organization_id, old.subtotal, old.shipping_fee, old.shipping_name,
                        old.is_pickup, old.tax_amount, old.total, old.recipient_name, old.recipient_phone, old.address,
                        old.hold_expires_at, old.idempotency_key, old.request_fingerprint)
                    or (old.invoice_id is not null and new.invoice_id is distinct from old.invoice_id) then
                    raise exception 'isi pesanan tidak bisa diubah';
                end if;
                if new.status <> old.status and (old.status, new.status) not in (
                    ('menunggu_bayar', 'dibayar'), ('menunggu_bayar', 'batal'), ('dibayar', 'diproses'), ('dibayar', 'batal'),
                    ('diproses', 'dikirim'), ('diproses', 'batal'), ('dikirim', 'selesai')) then
                    raise exception 'status pesanan tidak boleh melompat';
                end if;
                return new;
            end $$;
            create trigger orders_no_tamper before insert or update or delete on orders
                for each row execute function orders_guard();

            create trigger order_items_no_change before update or delete on order_items
                for each row execute function ledger_entries_append_only();

            create or replace function shipments_guard() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'pengiriman tidak boleh dihapus';
                end if;
                if new.order_id <> old.order_id or (new.status <> old.status and (old.status, new.status) not in (
                    ('disiapkan', 'dikirim'), ('dikirim', 'diterima'))) then
                    raise exception 'status pengiriman tidak boleh melompat';
                end if;
                return new;
            end $$;
            create trigger shipments_no_tamper before update or delete on shipments
                for each row execute function shipments_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('shipments');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        DB::statement('drop sequence if exists order_number_seq');
        DB::unprepared('drop function if exists orders_guard(); drop function if exists shipments_guard()');
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
