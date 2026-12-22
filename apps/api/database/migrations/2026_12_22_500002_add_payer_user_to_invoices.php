<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Pendaftar belum punya profil anggota atau chapter, jadi tagihan registrasi atas nama akunnya. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('payer_user_id')->nullable()->index()->constrained('users')->restrictOnDelete();
        });

        DB::statement('alter table invoices drop constraint invoices_one_payer_check');
        DB::statement('alter table invoices add constraint invoices_one_payer_check check (num_nonnulls(payer_member_profile_id, payer_organization_id, payer_user_id) = 1)');
        DB::statement("alter table invoices add constraint invoices_user_payer_check check (payer_user_id is null or purpose in ('registrasi_member', 'registrasi_chapter'))");

        $this->guard(withUser: true);
    }

    public function down(): void
    {
        $this->guard(withUser: false);
        DB::statement('alter table invoices drop constraint invoices_user_payer_check');
        DB::statement('alter table invoices drop constraint invoices_one_payer_check');
        Schema::table('invoices', fn (Blueprint $table) => $table->dropConstrainedForeignId('payer_user_id'));
        DB::statement('alter table invoices add constraint invoices_one_payer_check check (num_nonnulls(payer_member_profile_id, payer_organization_id) = 1)');
    }

    private function guard(bool $withUser): void
    {
        $new = $withUser ? ', new.payer_user_id' : '';
        $old = $withUser ? ', old.payer_user_id' : '';

        DB::unprepared(<<<SQL
            create or replace function invoices_guard() returns trigger language plpgsql as \$\$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'invoice tidak boleh dihapus';
                end if;
                if old.status in ('lunas', 'batal', 'kedaluwarsa') then
                    raise exception 'invoice berstatus final tidak bisa diubah';
                end if;
                if row(new.number, new.organization_id, new.financial_account_id, new.bank_name, new.account_number,
                        new.account_holder, new.payer_member_profile_id, new.payer_organization_id, new.purpose,
                        new.reference_type, new.reference_id, new.fee_schedule_id, new.amount, new.allows_partial,
                        new.idempotency_key, new.request_fingerprint{$new})
                    is distinct from
                   row(old.number, old.organization_id, old.financial_account_id, old.bank_name, old.account_number,
                        old.account_holder, old.payer_member_profile_id, old.payer_organization_id, old.purpose,
                        old.reference_type, old.reference_id, old.fee_schedule_id, old.amount, old.allows_partial,
                        old.idempotency_key, old.request_fingerprint{$old}) then
                    raise exception 'isi invoice tidak bisa diubah';
                end if;
                if new.paid_amount < old.paid_amount then
                    raise exception 'jumlah terbayar tidak bisa berkurang';
                end if;
                return new;
            end \$\$;
            SQL);
    }
};
