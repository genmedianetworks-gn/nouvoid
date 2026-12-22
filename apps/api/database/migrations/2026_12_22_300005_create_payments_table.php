<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('proof_id');
            $table->bigInteger('amount');
            // Lebih bayar: diisi saat verifikasi. Pengembaliannya belum punya aturan.
            $table->bigInteger('excess_amount')->default(0);
            $table->date('transferred_on');
            $table->string('bank_reference', 64)->nullable();
            $table->string('status', 24)->default('menunggu_verifikasi');
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('verified_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestampsTz();

            $table->foreign(['proof_id', 'invoice_id'], 'payments_proof_foreign')
                ->references(['id', 'invoice_id'])->on('payment_proofs')->restrictOnDelete();
        });

        DB::statement('alter table payments add constraint payments_amount_check check (amount > 0 and excess_amount >= 0 and excess_amount < amount)');
        DB::statement("alter table payments add constraint payments_status_check check (
            (status = 'menunggu_verifikasi' and verified_by is null and verified_at is null and rejection_reason is null and excess_amount = 0)
            or (status = 'terverifikasi' and verified_by is not null and verified_at is not null and rejection_reason is null)
            or (status = 'ditolak' and verified_by is not null and verified_at is not null and rejection_reason is not null and excess_amount = 0))");
        DB::statement('alter table payments add constraint payments_not_self_check check (verified_by <> submitted_by)');
        DB::statement("create unique index payments_one_pending_per_invoice on payments (invoice_id) where status = 'menunggu_verifikasi'");
        DB::statement("create unique index payments_bank_reference_unique on payments (upper(regexp_replace(bank_reference, '\\s', '', 'g')))
            where status = 'terverifikasi' and bank_reference is not null");

        DB::unprepared(<<<'SQL'
            create or replace function payments_guard() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'payment tidak boleh dihapus';
                end if;
                if old.status <> 'menunggu_verifikasi' then
                    raise exception 'payment sudah diproses';
                end if;
                if row(new.invoice_id, new.proof_id, new.amount, new.submitted_by, new.transferred_on)
                    is distinct from row(old.invoice_id, old.proof_id, old.amount, old.submitted_by, old.transferred_on) then
                    raise exception 'isi payment tidak bisa diubah';
                end if;
                return new;
            end $$;
            create trigger payments_no_tamper before update or delete on payments
                for each row execute function payments_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        DB::unprepared('drop function if exists payments_guard()');
    }
};
