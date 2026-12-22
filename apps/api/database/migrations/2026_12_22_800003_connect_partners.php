<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Sambungan mitra ke listing, moderasi, media, forum, izin, invoice, dan buku kas. */
return new class extends Migration
{
    private const PERMISSIONS_BEFORE = [
        'org.view_status_reason', 'units.manage', 'positions.manage', 'terms.manage', 'assignments.manage',
        'chapter_heads.recognize', 'members.manage', 'payments.verify', 'cash.record', 'reports.publish',
        'partners.review_documents', 'partners.approve_material', 'org_bills.pay',
        'member_registrations.decide', 'chapter_registrations.screen', 'chapter_registrations.moderate', 'members.view',
        'dues.manage', 'content.moderate', 'forum_categories.manage',
    ];

    private const PERMISSIONS_ADDED = ['partners.local_input', 'partners.revoke'];

    private const PURPOSES = "'registrasi_member', 'registrasi_chapter', 'perpanjangan', 'iuran_tahunan_chapter', 'iuran_bulanan_regional', 'langganan_mitra', 'pesanan'";

    public function up(): void
    {
        $this->permissions([...self::PERMISSIONS_BEFORE, ...self::PERMISSIONS_ADDED]);
        $this->invoices(self::PURPOSES.", 'layanan_mitra'", "'registrasi_member', 'registrasi_chapter', 'langganan_mitra', 'layanan_mitra'");
        $this->replaceCheck('fee_schedules', 'fee_schedules_purpose_check', 'purpose in ('.self::PURPOSES.", 'layanan_mitra')");

        // Listing mitra dimiliki akun, sehingga mitra non-anggota bisa punya listing tanpa profil anggota.
        Schema::table('listings', function (Blueprint $table) {
            $table->foreignId('partner_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignId('seller_user_id')->nullable()->constrained('users')->restrictOnDelete();
        });
        DB::statement('update listings set seller_user_id = member_profiles.user_id from member_profiles where member_profiles.id = listings.seller_member_id');
        DB::statement('alter table listings alter column seller_user_id set not null');
        DB::statement('alter table listings alter column seller_member_id drop not null');
        DB::statement('alter table listings add constraint listings_seller_check check (seller_member_id is not null or partner_id is not null)');
        DB::statement('alter table listings drop constraint listings_seller_member_id_idempotency_key_unique');
        DB::statement('create unique index listings_seller_key_unique on listings (seller_user_id, idempotency_key)');
        DB::statement('drop index listings_one_active_title');
        DB::statement("create unique index listings_one_active_title on listings (seller_user_id, coalesce(partner_id, 0), category, lower(title)) where status = 'aktif'");

        Schema::table('content_violations', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->index()->constrained('users')->restrictOnDelete();
        });
        DB::statement('update content_violations set user_id = member_profiles.user_id from member_profiles where member_profiles.id = content_violations.member_profile_id');
        DB::statement('alter table content_violations alter column user_id set not null');
        DB::statement('alter table content_violations alter column member_profile_id drop not null');

        $this->replaceCheck('content_reports', 'content_reports_target_check', "target_type in ('thread', 'post', 'listing', 'user', 'partner', 'ulasan')");
        $this->replaceCheck('media', 'media_owner_type_check', "owner_type in ('thread', 'listing', 'dokumen', 'banner', 'highlight')");

        Schema::table('forum_categories', function (Blueprint $table) {
            $table->boolean('relevant_bengkel')->default(false);
            $table->boolean('relevant_toko')->default(false);
        });

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->foreignId('guarantee_claim_id')->nullable()->constrained('partner_guarantee_claims')->restrictOnDelete();
        });
        DB::statement("alter table ledger_entries add constraint ledger_entries_claim_check check (guarantee_claim_id is null or kind = 'pembalik')");
        $this->ledgerGuard(true);
    }

    public function down(): void
    {
        $this->ledgerGuard(false);
        DB::statement('alter table ledger_entries drop constraint ledger_entries_claim_check');
        Schema::table('ledger_entries', fn (Blueprint $table) => $table->dropConstrainedForeignId('guarantee_claim_id'));
        Schema::table('forum_categories', fn (Blueprint $table) => $table->dropColumn(['relevant_bengkel', 'relevant_toko']));

        DB::statement("delete from media where owner_type in ('dokumen', 'banner', 'highlight')");
        DB::statement("delete from content_reports where target_type in ('partner', 'ulasan')");
        $this->replaceCheck('media', 'media_owner_type_check', "owner_type in ('thread', 'listing')");
        $this->replaceCheck('content_reports', 'content_reports_target_check', "target_type in ('thread', 'post', 'listing', 'user')");

        DB::statement('delete from content_violations where member_profile_id is null');
        DB::statement('alter table content_violations alter column member_profile_id set not null');
        Schema::table('content_violations', fn (Blueprint $table) => $table->dropConstrainedForeignId('user_id'));

        DB::statement('delete from listings where seller_member_id is null');
        DB::statement('drop index listings_one_active_title');
        DB::statement('drop index listings_seller_key_unique');
        DB::statement('alter table listings drop constraint listings_seller_check');
        DB::statement('alter table listings alter column seller_member_id set not null');
        Schema::table('listings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('partner_id');
            $table->dropConstrainedForeignId('seller_user_id');
            $table->unique(['seller_member_id', 'idempotency_key']);
        });
        DB::statement("create unique index listings_one_active_title on listings (seller_member_id, category, lower(title)) where status = 'aktif'");

        $this->replaceCheck('fee_schedules', 'fee_schedules_purpose_check', 'purpose in ('.self::PURPOSES.')');
        DB::table('role_permissions')->whereIn('permission', self::PERMISSIONS_ADDED)->delete();
        $this->permissions(self::PERMISSIONS_BEFORE);
        // Constraint invoice lama dipasang kembali tanpa memeriksa tagihan mitra yang sudah terbit.
        $this->invoices(self::PURPOSES.", 'layanan_mitra'", "'registrasi_member', 'registrasi_chapter', 'langganan_mitra', 'layanan_mitra'");
        if (! DB::table('invoices')->whereIn('purpose', ['langganan_mitra', 'layanan_mitra'])->exists()) {
            $this->invoices(self::PURPOSES, "'registrasi_member', 'registrasi_chapter'");
        }
    }

    private function permissions(array $codes): void
    {
        $list = "'".implode("', '", $codes)."'";
        $this->replaceCheck('role_permissions', 'role_permissions_permission_check', "permission in ({$list})");
    }

    private function invoices(string $purposes, string $userPayerPurposes): void
    {
        $this->replaceCheck('invoices', 'invoices_purpose_check', "purpose in ({$purposes})");
        $this->replaceCheck('invoices', 'invoices_user_payer_check', "payer_user_id is null or purpose in ({$userPayerPurposes})");
    }

    private function replaceCheck(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} drop constraint {$name}");
        DB::statement("alter table {$table} add constraint {$name} check ({$expression})");
    }

    /**
     * Entri pembayaran tetap tidak bisa dibalik, kecuali oleh klaim garansi yang sudah disetujui
     * atas langganan mitra itu, dan tidak melebihi jumlah klaimnya.
     */
    private function ledgerGuard(bool $withGuarantee): void
    {
        $exception = $withGuarantee ? <<<'SQL'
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
            SQL : <<<'SQL'
            if origin.kind in ('pembayaran', 'pembalik') then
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
