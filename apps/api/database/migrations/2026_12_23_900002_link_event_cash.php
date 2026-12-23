<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OLD_REFERENCE = "(kind = 'pembayaran' and direction = 'masuk' and payment_id is not null and num_nonnulls(expense_id, transfer_id, reverses_entry_id) = 0)
        or (kind = 'pengeluaran' and direction = 'keluar' and num_nonnulls(payment_id, transfer_id, reverses_entry_id) = 0 and expense_id is not null)
        or (kind = 'transfer' and transfer_id is not null and num_nonnulls(payment_id, expense_id, reverses_entry_id) = 0)
        or (kind = 'pembalik' and reverses_entry_id is not null and reason is not null and btrim(reason) <> ''
            and num_nonnulls(payment_id, expense_id, transfer_id) = 0)";

    public function up(): void
    {
        // Satu kas per event. Kas tanpa event tetap satu per jenis per organisasi.
        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->foreignId('event_id')->nullable()->constrained()->restrictOnDelete();
        });
        DB::statement('drop index financial_accounts_one_active_per_type');
        DB::statement("create unique index financial_accounts_one_active_per_type on financial_accounts (organization_id, type) where status = 'aktif' and event_id is null");
        DB::statement('create unique index financial_accounts_one_per_event on financial_accounts (event_id) where event_id is not null');
        DB::statement("alter table financial_accounts add constraint financial_accounts_event_check check (event_id is null or type = 'event')");

        Schema::create('cash_incomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('financial_account_id')->index();
            $table->string('category', 24);
            $table->bigInteger('amount');
            $table->date('received_on');
            $table->string('donor_name', 100)->nullable();
            $table->string('description', 500);
            $table->string('bank_reference', 64)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 100);
            $table->char('request_fingerprint', 64);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['created_by', 'idempotency_key']);
            $table->foreign(['financial_account_id', 'organization_id'], 'cash_incomes_account_foreign')
                ->references(['id', 'organization_id'])->on('financial_accounts')->restrictOnDelete();
        });
        DB::statement("alter table cash_incomes add constraint cash_incomes_value_check check (amount > 0 and category in ('donasi', 'pemasukan_lain'))");
        DB::statement("create unique index cash_incomes_bank_reference_unique on cash_incomes (upper(regexp_replace(bank_reference, '\\s', '', 'g'))) where bank_reference is not null");

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->foreignId('cash_income_id')->nullable()->constrained()->restrictOnDelete();
        });
        $this->referenceCheck('(cash_income_id is null and ('.self::OLD_REFERENCE."))
            or (kind = 'pemasukan' and direction = 'masuk' and cash_income_id is not null
                and num_nonnulls(payment_id, expense_id, transfer_id, reverses_entry_id) = 0)");
        DB::statement("create unique index ledger_entries_one_per_income on ledger_entries (cash_income_id) where kind = 'pemasukan'");

        Schema::create('cash_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignId('cash_income_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->string('disk', 32);
            $table->string('path');
            $table->string('mime', 32);
            $table->integer('bytes');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });
        DB::statement('alter table cash_receipts add constraint cash_receipts_subject_check check (num_nonnulls(expense_id, cash_income_id) = 1)');

        DB::unprepared(<<<'SQL'
            create trigger cash_incomes_no_change before update or delete on cash_incomes
                for each row execute function ledger_entries_append_only();

            create or replace function cash_incomes_check_insert() returns trigger language plpgsql as $$
            begin
                if not exists (select 1 from financial_accounts where id = new.financial_account_id and event_id is not null) then
                    raise exception 'pemasukan manual hanya untuk kas event';
                end if;
                return new;
            end $$;
            create trigger cash_incomes_rules before insert on cash_incomes
                for each row execute function cash_incomes_check_insert();

            -- Kas event tidak boleh menjadi sumber pemindahan. Pembalikan memakai jenis 'pembalik'.
            create or replace function ledger_entries_check_event_cash() returns trigger language plpgsql as $$
            begin
                if new.kind = 'transfer' and new.direction = 'keluar'
                    and exists (select 1 from financial_accounts where id = new.financial_account_id and event_id is not null) then
                    raise exception 'dana kas event tidak bisa dipindahkan';
                end if;
                return new;
            end $$;
            create trigger ledger_entries_event_cash before insert on ledger_entries
                for each row execute function ledger_entries_check_event_cash();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists ledger_entries_event_cash on ledger_entries; drop function if exists ledger_entries_check_event_cash()');
        Schema::dropIfExists('cash_receipts');
        DB::statement('drop index ledger_entries_one_per_income');
        $this->referenceCheck(self::OLD_REFERENCE);
        Schema::table('ledger_entries', fn (Blueprint $table) => $table->dropConstrainedForeignId('cash_income_id'));
        Schema::dropIfExists('cash_incomes');
        DB::unprepared('drop function if exists cash_incomes_check_insert()');
        DB::statement('drop index financial_accounts_one_per_event');
        DB::statement('drop index financial_accounts_one_active_per_type');
        DB::statement('alter table financial_accounts drop constraint financial_accounts_event_check');
        Schema::table('financial_accounts', fn (Blueprint $table) => $table->dropConstrainedForeignId('event_id'));
        DB::statement("create unique index financial_accounts_one_active_per_type on financial_accounts (organization_id, type) where status = 'aktif'");
    }

    private function referenceCheck(string $expression): void
    {
        DB::statement('alter table ledger_entries drop constraint ledger_entries_reference_check');
        DB::statement("alter table ledger_entries add constraint ledger_entries_reference_check check ({$expression})");
    }
};
