<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Retensi data pribadi (K5=A): membuka pengecualian sempit pada dua trigger penjaga. */
return new class extends Migration
{
    public function up(): void
    {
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
                -- Retensi: setelah pesanan selesai atau batal, nomor HP dan alamat boleh diganti penanda saja.
                if old.status in ('selesai', 'batal') and new.status = old.status
                    and new.recipient_phone = '[dihapus]' and (new.address is null or new.address = '[dihapus]')
                    and (to_jsonb(new) - 'recipient_phone' - 'address' - 'updated_at') = (to_jsonb(old) - 'recipient_phone' - 'address' - 'updated_at') then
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
            create or replace function partner_events_append_only() returns trigger language plpgsql as $$
            begin
                -- Retensi: catatan kunjungan lama boleh dihapus; klik WhatsApp tetap (dasar garansi).
                if tg_op = 'DELETE' and old.type in ('lihat_profil', 'lihat_listing') and old.occurred_on < current_date - interval '13 months' then
                    return old;
                end if;
                raise exception 'log kejadian mitra hanya bertambah';
            end $$;
            SQL);
    }

    public function down(): void
    {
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
            create or replace function partner_events_append_only() returns trigger language plpgsql as $$
            begin
                raise exception 'log kejadian mitra hanya bertambah';
            end $$;
            SQL);
    }
};
