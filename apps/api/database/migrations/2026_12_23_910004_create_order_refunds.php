<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Pengembalian dana pesanan, dan sambungan merchandise ke buku kas, tagihan, media, serta izin. */
return new class extends Migration
{
    private const PERMISSIONS = [
        'org.view_status_reason', 'units.manage', 'positions.manage', 'terms.manage', 'assignments.manage',
        'chapter_heads.recognize', 'members.manage', 'payments.verify', 'cash.record', 'reports.publish',
        'partners.review_documents', 'partners.approve_material', 'org_bills.pay',
        'member_registrations.decide', 'chapter_registrations.screen', 'chapter_registrations.moderate', 'members.view',
        'dues.manage', 'content.moderate', 'forum_categories.manage', 'partners.local_input', 'partners.revoke', 'events.manage',
    ];

    private const USER_PAYERS = "'registrasi_member', 'registrasi_chapter', 'langganan_mitra', 'layanan_mitra'";

    public function up(): void
    {
        Schema::create('order_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->unique()->constrained()->restrictOnDelete();
            $table->bigInteger('amount');
            $table->string('cause', 20);
            $table->string('status', 16)->default('menunggu');
            $table->string('bank_reference', 64)->nullable();
            $table->date('refunded_on')->nullable();
            $table->foreignId('refunded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement("alter table order_refunds add constraint order_refunds_value_check check (amount > 0
            and cause in ('terlambat', 'dibatalkan_penjual') and status in ('menunggu', 'dikembalikan')
            and (status = 'dikembalikan') = (bank_reference is not null and refunded_on is not null and refunded_by is not null))");

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->foreignId('order_refund_id')->nullable()->unique()->constrained('order_refunds')->restrictOnDelete();
        });
        DB::statement("alter table ledger_entries add constraint ledger_entries_refund_check check (order_refund_id is null or kind = 'pembalik')");
        $this->ledgerGuard(true);

        DB::unprepared(<<<'SQL'
            create or replace function order_refunds_guard() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'pengembalian tidak boleh dihapus';
                end if;
                if old.status = 'dikembalikan' or row(new.order_id, new.payment_id, new.amount, new.cause)
                    is distinct from row(old.order_id, old.payment_id, old.amount, old.cause) then
                    raise exception 'pengembalian tidak bisa diubah';
                end if;
                return new;
            end $$;
            create trigger order_refunds_no_tamper before update or delete on order_refunds
                for each row execute function order_refunds_guard();
            SQL);

        // Pembayaran terlambat tidak melunasi apa pun: seluruhnya tercatat sebagai kelebihan.
        $this->replaceCheck('payments', 'payments_amount_check', 'amount > 0 and excess_amount >= 0 and excess_amount <= amount');
        $this->replaceCheck('invoices', 'invoices_user_payer_check', 'payer_user_id is null or purpose in ('.self::USER_PAYERS.", 'pesanan')");
        $this->replaceCheck('media', 'media_owner_type_check', "owner_type in ('thread', 'listing', 'dokumen', 'banner', 'highlight', 'product')");
        $this->permissions([...self::PERMISSIONS, 'merchandise.sell']);

        DB::table('rule_settings')->insertOrIgnore([
            ['key' => 'orders.hold_hours', 'value' => json_encode(24), 'effective_from' => '2026-01-01'],
            ['key' => 'orders.max_unpaid', 'value' => json_encode(3), 'effective_from' => '2026-01-01'],
            ['key' => 'orders.max_quantity', 'value' => json_encode(10), 'effective_from' => '2026-01-01'],
        ]);
    }

    /** Gagal bila sudah ada pesanan atau pembayaran terlambat; data uang tidak dibuang diam-diam. */
    public function down(): void
    {
        DB::table('role_permissions')->where('permission', 'merchandise.sell')->delete();
        $this->permissions(self::PERMISSIONS);
        DB::statement("delete from media where owner_type = 'product'");
        $this->replaceCheck('media', 'media_owner_type_check', "owner_type in ('thread', 'listing', 'dokumen', 'banner', 'highlight')");
        $this->replaceCheck('invoices', 'invoices_user_payer_check', 'payer_user_id is null or purpose in ('.self::USER_PAYERS.')');
        $this->replaceCheck('payments', 'payments_amount_check', 'amount > 0 and excess_amount >= 0 and excess_amount < amount');
        $this->ledgerGuard(false);
        DB::statement('alter table ledger_entries drop constraint ledger_entries_refund_check');
        Schema::table('ledger_entries', fn (Blueprint $table) => $table->dropConstrainedForeignId('order_refund_id'));
        Schema::dropIfExists('order_refunds');
        DB::unprepared('drop function if exists order_refunds_guard()');
    }

    private function permissions(array $codes): void
    {
        $this->replaceCheck('role_permissions', 'role_permissions_permission_check', "permission in ('".implode("', '", $codes)."')");
    }

    private function replaceCheck(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} drop constraint {$name}");
        DB::statement("alter table {$table} add constraint {$name} check ({$expression})");
    }

    /**
     * Entri pembayaran tetap tidak bisa dibalik, kecuali oleh klaim garansi mitra yang disetujui
     * atau oleh pengembalian pesanan yang menunjuk pembayaran itu dengan jumlah yang sama.
     */
    private function ledgerGuard(bool $withRefund): void
    {
        $exception = $withRefund ? <<<'SQL'
            if origin.kind = 'pembayaran' and new.guarantee_claim_id is not null then
                select c.refund_amount into claim_amount
                    from partner_guarantee_claims c
                    join partner_subscriptions s on s.partner_id = c.partner_id
                    join invoices i on i.id = s.invoice_id
                    join payments p on p.invoice_id = i.id
                    where c.id = new.guarantee_claim_id and c.status = 'disetujui' and p.id = origin.payment_id;
                if claim_amount is null then
                    raise exception 'entri pembayaran tidak bisa dibalik';
                end if;
                select coalesce(sum(amount), 0) into used from ledger_entries where guarantee_claim_id = new.guarantee_claim_id;
                if used + new.amount > claim_amount then
                    raise exception 'pembalik melebihi klaim garansi';
                end if;
            elsif origin.kind = 'pembayaran' and new.order_refund_id is not null then
                if not exists (select 1 from order_refunds r where r.id = new.order_refund_id
                    and r.payment_id = origin.payment_id and r.amount = new.amount) then
                    raise exception 'entri pembayaran tidak bisa dibalik';
                end if;
            elsif origin.kind in ('pembayaran', 'pembalik') then
                raise exception 'entri % tidak bisa dibalik', origin.kind;
            end if;
            SQL : <<<'SQL'
            if origin.kind = 'pembayaran' and new.guarantee_claim_id is not null then
                select c.refund_amount into claim_amount
                    from partner_guarantee_claims c
                    join partner_subscriptions s on s.partner_id = c.partner_id
                    join invoices i on i.id = s.invoice_id
                    join payments p on p.invoice_id = i.id
                    where c.id = new.guarantee_claim_id and c.status = 'disetujui' and p.id = origin.payment_id;
                if claim_amount is null then
                    raise exception 'entri pembayaran tidak bisa dibalik';
                end if;
                select coalesce(sum(amount), 0) into used from ledger_entries where guarantee_claim_id = new.guarantee_claim_id;
                if used + new.amount > claim_amount then
                    raise exception 'pembalik melebihi klaim garansi';
                end if;
            elsif origin.kind in ('pembayaran', 'pembalik') then
                raise exception 'entri % tidak bisa dibalik', origin.kind;
            end if;
            SQL;

        DB::unprepared(<<<SQL
            create or replace function ledger_entries_check_insert() returns trigger language plpgsql as \$\$
            declare origin ledger_entries%rowtype; available bigint; claim_amount bigint; used bigint;
            begin
                if new.kind = 'pembalik' then
                    select * into origin from ledger_entries where id = new.reverses_entry_id;
                    if origin.financial_account_id <> new.financial_account_id or origin.direction = new.direction then
                        raise exception 'pembalik harus di kas yang sama dan berlawanan arah';
                    end if;
                    {$exception}
                    if new.amount > origin.amount then
                        raise exception 'pembalik melebihi jumlah asal';
                    end if;
                end if;
                if new.direction = 'keluar' then
                    select opening_balance into available from financial_accounts where id = new.financial_account_id for update;
                    select available + coalesce(sum(case when direction = 'masuk' then amount else -amount end), 0)
                        into available from ledger_entries where financial_account_id = new.financial_account_id;
                    if new.amount > available then
                        raise exception 'saldo kas tidak cukup';
                    end if;
                end if;
                return new;
            end \$\$;
            SQL);
    }
};
