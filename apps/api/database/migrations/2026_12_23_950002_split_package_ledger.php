<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Satu pembayaran paket menghasilkan dua entri: tiket dan merchandise.
        DB::statement('drop index ledger_entries_one_per_payment');
        DB::statement("create unique index ledger_entries_one_per_payment on ledger_entries (payment_id) where kind = 'pembayaran' and category <> 'merchandise'");
        DB::statement("create unique index ledger_entries_one_goods_per_payment on ledger_entries (payment_id) where kind = 'pembayaran' and category = 'merchandise'");

        DB::unprepared(<<<'SQL'
            create or replace function ledger_entries_check_package() returns trigger language plpgsql as $$
            declare paid bigint; received bigint;
            begin
                if new.kind <> 'pembayaran' then
                    return new;
                end if;
                if new.category = 'merchandise' and not exists (select 1 from event_registrations
                    where id = new.registration_id and goods_amount + shipping_fee = new.amount) then
                    raise exception 'entri merchandise harus sama dengan nilai barang pesanan';
                end if;
                -- Hanya pembayaran yang dipecah; entri ganda lainnya ditolak indeks unik.
                if new.category <> 'merchandise' and not exists (select 1 from ledger_entries
                    where payment_id = new.payment_id and kind = 'pembayaran' and category = 'merchandise') then
                    return new;
                end if;
                select amount into received from payments where id = new.payment_id for update;
                select coalesce(sum(amount), 0) into paid from ledger_entries where payment_id = new.payment_id and kind = 'pembayaran';
                if paid + new.amount > received then
                    raise exception 'entri melebihi uang yang diterima';
                end if;
                return new;
            end $$;
            create trigger ledger_entries_package before insert on ledger_entries
                for each row execute function ledger_entries_check_package();
            SQL);
        // Pengembalian karena event batal hanya untuk bagian tiket, bukan entri barang.
        $this->guard("and origin.category <> 'merchandise'");
    }

    public function down(): void
    {
        if (DB::table('ledger_entries')->where('category', 'merchandise')->exists()) {
            throw new RuntimeException('Sudah ada entri merchandise; rollback ditolak.');
        }
        $this->guard('');
        DB::unprepared('drop trigger ledger_entries_package on ledger_entries; drop function ledger_entries_check_package()');
        DB::statement('drop index ledger_entries_one_goods_per_payment');
        DB::statement('drop index ledger_entries_one_per_payment');
        DB::statement("create unique index ledger_entries_one_per_payment on ledger_entries (payment_id) where kind = 'pembayaran'");
    }

    /** Mengubah cabang pengembalian event pada fungsi buku kas yang sedang terpasang. */
    private function guard(string $extra): void
    {
        $source = DB::scalar("select pg_get_functiondef('ledger_entries_check_insert'::regproc)");
        $source = str_replace(" and origin.category <> 'merchandise'", '', $source);
        $marker = "origin.kind = 'pembayaran' and new.event_refund_id is not null";
        if (! str_contains($source, $marker)) {
            throw new RuntimeException('Fungsi buku kas tidak dikenali.');
        }
        DB::unprepared(str_replace($marker, trim("{$marker} {$extra}"), $source));
    }
};
