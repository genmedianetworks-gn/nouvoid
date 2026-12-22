<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create sequence if not exists invoice_number_seq');

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('financial_account_id');
            // Salinan rekening tujuan: tagihan yang sudah terbit tidak ikut berubah.
            $table->string('bank_name', 100);
            $table->string('account_number', 40);
            $table->string('account_holder', 150);
            $table->foreignId('payer_member_profile_id')->nullable()->index()->constrained('member_profiles')->restrictOnDelete();
            $table->foreignId('payer_organization_id')->nullable()->index()->constrained('organizations')->restrictOnDelete();
            $table->string('purpose', 30);
            $table->string('reference_type', 60);
            $table->unsignedBigInteger('reference_id');
            $table->foreignId('fee_schedule_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('amount');
            $table->bigInteger('paid_amount')->default(0);
            $table->boolean('allows_partial')->default(false);
            $table->string('status', 16)->default('terbit');
            $table->timestampTz('due_at');
            $table->timestampTz('expires_at')->nullable();
            $table->string('idempotency_key', 100)->unique();
            $table->char('request_fingerprint', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->foreign(['financial_account_id', 'organization_id'], 'invoices_account_foreign')
                ->references(['id', 'organization_id'])->on('financial_accounts')->restrictOnDelete();
        });

        // Ikut terhapus bersama tabelnya, termasuk oleh migrate:fresh.
        DB::statement('alter sequence invoice_number_seq owned by invoices.id');

        DB::statement('alter table invoices add constraint invoices_one_payer_check check (num_nonnulls(payer_member_profile_id, payer_organization_id) = 1)');
        DB::statement('alter table invoices add constraint invoices_payer_not_recipient_check check (payer_organization_id <> organization_id)');
        DB::statement("alter table invoices add constraint invoices_purpose_check check (purpose in (
            'registrasi_member', 'registrasi_chapter', 'perpanjangan', 'iuran_tahunan_chapter',
            'iuran_bulanan_regional', 'langganan_mitra', 'pesanan'))");
        DB::statement('alter table invoices add constraint invoices_amount_check check (amount > 0 and paid_amount between 0 and amount)');
        DB::statement("alter table invoices add constraint invoices_status_check check (
            (status = 'terbit' and paid_amount = 0)
            or (status = 'sebagian' and paid_amount > 0 and paid_amount < amount)
            or (status = 'lunas' and paid_amount = amount)
            or (status in ('batal', 'kedaluwarsa') and paid_amount = 0))");
        DB::statement("create unique index invoices_one_open_per_reference on invoices (purpose, reference_type, reference_id) where status in ('terbit', 'sebagian')");

        DB::unprepared(<<<'SQL'
            create or replace function invoices_guard() returns trigger language plpgsql as $$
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
                        new.idempotency_key, new.request_fingerprint)
                    is distinct from
                   row(old.number, old.organization_id, old.financial_account_id, old.bank_name, old.account_number,
                        old.account_holder, old.payer_member_profile_id, old.payer_organization_id, old.purpose,
                        old.reference_type, old.reference_id, old.fee_schedule_id, old.amount, old.allows_partial,
                        old.idempotency_key, old.request_fingerprint) then
                    raise exception 'isi invoice tidak bisa diubah';
                end if;
                if new.paid_amount < old.paid_amount then
                    raise exception 'jumlah terbayar tidak bisa berkurang';
                end if;
                return new;
            end $$;
            create trigger invoices_no_tamper before update or delete on invoices
                for each row execute function invoices_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
        DB::statement('drop sequence if exists invoice_number_seq');
        DB::unprepared('drop function if exists invoices_guard()');
    }
};
