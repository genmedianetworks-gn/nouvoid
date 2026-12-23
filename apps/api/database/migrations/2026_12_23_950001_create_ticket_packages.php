<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->timestampTz('package_deadline_at')->nullable();
            $table->string('handover', 8)->default('ambil');
            $table->bigInteger('shipping_fee')->default(0);
        });
        DB::statement("alter table events add constraint events_package_check check (
            handover in ('ambil', 'kirim', 'keduanya') and shipping_fee >= 0
            and (mode = 'berbayar' or (package_deadline_at is null and handover = 'ambil' and shipping_fee = 0)))");

        Schema::create('ticket_bundle_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_type_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->index()->constrained()->restrictOnDelete();
            $table->string('color', 40)->nullable();
            $table->integer('quantity');
            $table->bigInteger('unit_price');
            $table->timestampsTz();
        });
        DB::statement('alter table ticket_bundle_items add constraint ticket_bundle_items_check check (quantity > 0 and unit_price > 0)');
        DB::statement("create unique index ticket_bundle_items_one on ticket_bundle_items (ticket_type_id, product_id, coalesce(color, ''))");

        Schema::table('event_registrations', function (Blueprint $table) {
            $table->bigInteger('ticket_amount')->nullable();
            $table->bigInteger('goods_amount')->nullable();
            $table->bigInteger('shipping_fee')->nullable();
            $table->string('handover_method', 8)->nullable();
            $table->string('recipient_name', 150)->nullable();
            $table->string('recipient_phone', 30)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('goods_status', 8)->nullable();
            $table->string('goods_stock', 8)->nullable();
            $table->string('courier', 60)->nullable();
            $table->string('tracking_number', 64)->nullable();
            $table->timestampTz('goods_handed_at')->nullable();
            $table->foreignId('goods_handed_by')->nullable()->constrained('users')->restrictOnDelete();
        });
        DB::statement('update event_registrations set ticket_amount = price, goods_amount = 0, shipping_fee = 0 where ticket_type_id is not null');
        DB::statement("alter table event_registrations add constraint event_registrations_package_check check (
            (ticket_type_id is null and num_nonnulls(ticket_amount, goods_amount, shipping_fee, handover_method, goods_status, goods_stock, address) = 0)
            or (ticket_type_id is not null and num_nonnulls(ticket_amount, goods_amount, shipping_fee) = 3
                and ticket_amount > 0 and goods_amount >= 0 and shipping_fee >= 0 and price = ticket_amount + goods_amount + shipping_fee
                and ((goods_amount = 0 and shipping_fee = 0 and num_nonnulls(handover_method, goods_status, goods_stock, address) = 0)
                    or (goods_amount > 0 and num_nonnulls(handover_method, goods_status, goods_stock) = 3
                        and handover_method in ('ambil', 'kirim') and goods_status in ('menunggu', 'diambil', 'dikirim')
                        and goods_stock in ('ditahan', 'terjual', 'dilepas')
                        and (goods_status = 'menunggu' or goods_stock = 'terjual')
                        and (handover_method = 'ambil' or purged_at is not null
                            or num_nonnulls(recipient_name, recipient_phone, address) = 3)))))");

        Schema::create('registration_goods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('registration_id')->index()->constrained('event_registrations')->restrictOnDelete();
            // Tanpa FK: isi paket boleh diganti selama belum ada pembeli, dan baris ini salinannya.
            $table->unsignedBigInteger('bundle_item_id');
            $table->foreignId('product_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('product_variant_id')->index()->constrained()->restrictOnDelete();
            $table->string('product_name', 150);
            $table->string('sku', 64);
            $table->string('size', 4)->nullable();
            $table->string('sleeve', 8)->nullable();
            $table->string('color', 40)->nullable();
            $table->bigInteger('unit_price');
            $table->integer('quantity');
            $table->bigInteger('line_total');
            $table->timestampsTz();
        });
        DB::statement('alter table registration_goods add constraint registration_goods_check check (
            unit_price > 0 and quantity > 0 and line_total = unit_price * quantity)');
        DB::statement('create unique index registration_goods_one on registration_goods (registration_id, bundle_item_id)');

        DB::unprepared(<<<'SQL'
            -- Isi paket hanya untuk event berbayar dan beku setelah jenis tiketnya punya pembeli.
            create or replace function ticket_bundle_items_guard() returns trigger language plpgsql as $$
            declare kind bigint := case when tg_op = 'DELETE' then old.ticket_type_id else new.ticket_type_id end;
            begin
                if tg_op <> 'DELETE' and not exists (select 1 from ticket_types t join events e on e.id = t.event_id
                    where t.id = new.ticket_type_id and e.mode = 'berbayar') then
                    raise exception 'paket hanya untuk event berbayar';
                end if;
                if exists (select 1 from event_registrations where ticket_type_id = kind) then
                    raise exception 'isi paket terkunci setelah ada pembeli';
                end if;
                if tg_op = 'DELETE' then
                    return old;
                end if;
                return new;
            end $$;
            create trigger ticket_bundle_items_rules before insert or update or delete on ticket_bundle_items
                for each row execute function ticket_bundle_items_guard();

            -- Barang pesanan hanya boleh ganti varian; harga dan jumlahnya tetap.
            create or replace function registration_goods_guard() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'barang pesanan tidak boleh dihapus';
                end if;
                if row(new.registration_id, new.bundle_item_id, new.product_id, new.product_name, new.color, new.unit_price, new.quantity)
                    is distinct from row(old.registration_id, old.bundle_item_id, old.product_id, old.product_name, old.color, old.unit_price, old.quantity) then
                    raise exception 'barang pesanan hanya boleh ganti ukuran';
                end if;
                return new;
            end $$;
            create trigger registration_goods_rules before update or delete on registration_goods
                for each row execute function registration_goods_guard();
            SQL);
    }

    /** Ditolak database bila sudah ada paket terjual: kolom uang tidak bisa direkonstruksi. */
    public function down(): void
    {
        if (DB::table('registration_goods')->exists()) {
            throw new RuntimeException('Sudah ada pesanan paket; rollback ditolak.');
        }
        Schema::dropIfExists('registration_goods');
        DB::statement('alter table event_registrations drop constraint event_registrations_package_check');
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('goods_handed_by');
            $table->dropColumn(['ticket_amount', 'goods_amount', 'shipping_fee', 'handover_method', 'recipient_name', 'recipient_phone',
                'address', 'goods_status', 'goods_stock', 'courier', 'tracking_number', 'goods_handed_at']);
        });
        Schema::dropIfExists('ticket_bundle_items');
        DB::statement('alter table events drop constraint events_package_check');
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn(['package_deadline_at', 'handover', 'shipping_fee']));
        DB::unprepared('drop function if exists ticket_bundle_items_guard(); drop function if exists registration_goods_guard()');
    }
};
