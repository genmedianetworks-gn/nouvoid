<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('financial_account_id');
            $table->string('purpose', 24);
            $table->string('category', 60);
            $table->bigInteger('amount');
            $table->string('recipient_name', 150);
            $table->string('description', 1000);
            $table->foreignId('submitter_user_id')->constrained('users')->restrictOnDelete();
            $table->boolean('submitter_is_beneficiary');
            $table->string('status', 16)->default('diajukan');
            // Salinan aturan saat diajukan; perubahan rule_settings hanya berlaku ke depan.
            $table->boolean('requires_unanimous')->default(false);
            $table->bigInteger('threshold_snapshot')->nullable();
            $table->smallInteger('min_approvals')->nullable();
            $table->timestampTz('voting_deadline_at')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('paid_at')->nullable();
            $table->string('bank_reference', 64)->nullable();
            $table->string('idempotency_key', 100);
            $table->char('request_fingerprint', 64);
            $table->timestampsTz();

            $table->unique(['submitter_user_id', 'idempotency_key']);
            $table->unique(['id', 'organization_id']);
            $table->foreign(['financial_account_id', 'organization_id'], 'expenses_account_foreign')
                ->references(['id', 'organization_id'])->on('financial_accounts')->restrictOnDelete();
        });

        DB::statement('alter table expenses add constraint expenses_amount_check check (amount > 0)');
        DB::statement("alter table expenses add constraint expenses_purpose_check check (purpose in ('operasional', 'event', 'produksi_merchandise'))");
        DB::statement("alter table expenses add constraint expenses_status_check check (
            status in ('diajukan', 'disetujui', 'ditolak', 'dibatalkan', 'dibayar', 'tercatat')
            and (status in ('dibayar', 'tercatat')) = (paid_at is not null and paid_by is not null))");
        DB::statement("create unique index expenses_bank_reference_unique on expenses (upper(regexp_replace(bank_reference, '\\s', '', 'g'))) where bank_reference is not null");

        DB::unprepared(<<<'SQL'
            create or replace function expenses_guard() returns trigger language plpgsql as $$
            declare account_type text;
            begin
                if tg_op = 'DELETE' then
                    raise exception 'pengeluaran tidak boleh dihapus';
                end if;
                if tg_op = 'INSERT' then
                    select type into account_type from financial_accounts where id = new.financial_account_id;
                    if not (case new.purpose when 'event' then account_type = 'event'
                            when 'produksi_merchandise' then account_type = 'merchandise'
                            else account_type in ('umum', 'internal_chapter') end) then
                        raise exception 'kas tidak sesuai tujuan pengeluaran';
                    end if;
                    return new;
                end if;
                if row(new.organization_id, new.financial_account_id, new.purpose, new.category, new.amount, new.recipient_name,
                        new.description, new.submitter_user_id, new.submitter_is_beneficiary, new.requires_unanimous,
                        new.threshold_snapshot, new.min_approvals, new.voting_deadline_at)
                    is distinct from
                   row(old.organization_id, old.financial_account_id, old.purpose, old.category, old.amount, old.recipient_name,
                        old.description, old.submitter_user_id, old.submitter_is_beneficiary, old.requires_unanimous,
                        old.threshold_snapshot, old.min_approvals, old.voting_deadline_at) then
                    raise exception 'isi pengeluaran tidak bisa diubah';
                end if;
                if old.status in ('ditolak', 'dibatalkan', 'tercatat') then
                    raise exception 'pengeluaran berstatus final tidak bisa diubah';
                end if;
                return new;
            end $$;
            create trigger expenses_no_tamper before insert or update or delete on expenses
                for each row execute function expenses_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        DB::unprepared('drop function if exists expenses_guard()');
    }
};
