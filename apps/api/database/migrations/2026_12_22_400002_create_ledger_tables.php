<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('from_account_id');
            $table->unsignedBigInteger('to_account_id');
            $table->bigInteger('amount');
            $table->string('reason', 500);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 100);
            $table->char('request_fingerprint', 64);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['created_by', 'idempotency_key']);
            foreach (['from_account_id' => 'transfers_from_foreign', 'to_account_id' => 'transfers_to_foreign'] as $column => $name) {
                $table->foreign([$column, 'organization_id'], $name)
                    ->references(['id', 'organization_id'])->on('financial_accounts')->restrictOnDelete();
            }
        });
        DB::statement('alter table transfers add constraint transfers_check check (amount > 0 and from_account_id <> to_account_id)');

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('financial_account_id');
            $table->date('entry_date');
            $table->string('direction', 8);
            $table->bigInteger('amount');
            $table->string('kind', 16);
            $table->string('category', 60);
            $table->string('description', 500);
            $table->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('expense_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('transfer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('reverses_entry_id')->nullable()->constrained('ledger_entries')->restrictOnDelete();
            $table->string('reason', 500)->nullable();
            // Registrasi dan iuran tahunan chapter: rinciannya tidak boleh masuk laporan publik.
            $table->boolean('restricted')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['financial_account_id', 'id']);
            $table->foreign(['financial_account_id', 'organization_id'], 'ledger_entries_account_foreign')
                ->references(['id', 'organization_id'])->on('financial_accounts')->restrictOnDelete();
        });

        DB::statement("alter table ledger_entries add constraint ledger_entries_value_check check (amount > 0 and direction in ('masuk', 'keluar'))");
        DB::statement("alter table ledger_entries add constraint ledger_entries_reference_check check (
            (kind = 'pembayaran' and direction = 'masuk' and payment_id is not null and num_nonnulls(expense_id, transfer_id, reverses_entry_id) = 0)
            or (kind = 'pengeluaran' and direction = 'keluar' and num_nonnulls(payment_id, transfer_id, reverses_entry_id) = 0 and expense_id is not null)
            or (kind = 'transfer' and transfer_id is not null and num_nonnulls(payment_id, expense_id, reverses_entry_id) = 0)
            or (kind = 'pembalik' and reverses_entry_id is not null and reason is not null and btrim(reason) <> ''
                and num_nonnulls(payment_id, expense_id, transfer_id) = 0))");
        DB::statement("create unique index ledger_entries_one_per_payment on ledger_entries (payment_id) where kind = 'pembayaran'");
        DB::statement("create unique index ledger_entries_one_per_expense on ledger_entries (expense_id) where kind = 'pengeluaran'");
        DB::statement("create unique index ledger_entries_one_per_transfer_leg on ledger_entries (transfer_id, direction) where kind = 'transfer'");
        DB::statement('create unique index ledger_entries_one_reversal on ledger_entries (reverses_entry_id)');

        DB::unprepared(<<<'SQL'
            create or replace function ledger_entries_append_only() returns trigger language plpgsql as $$
            begin
                raise exception '% hanya bertambah', tg_table_name;
            end $$;
            create trigger ledger_entries_no_change before update or delete on ledger_entries
                for each row execute function ledger_entries_append_only();
            create trigger ledger_entries_no_truncate before truncate on ledger_entries
                for each statement execute function ledger_entries_append_only();
            create trigger transfers_no_change before update or delete on transfers
                for each row execute function ledger_entries_append_only();
            create trigger transfers_no_truncate before truncate on transfers
                for each statement execute function ledger_entries_append_only();

            create or replace function ledger_entries_check_insert() returns trigger language plpgsql as $$
            declare origin ledger_entries%rowtype; available bigint;
            begin
                if new.kind = 'pembalik' then
                    select * into origin from ledger_entries where id = new.reverses_entry_id;
                    if origin.financial_account_id <> new.financial_account_id or origin.direction = new.direction then
                        raise exception 'pembalik harus di kas yang sama dan berlawanan arah';
                    end if;
                    if origin.kind in ('pembayaran', 'pembalik') then
                        raise exception 'entri % tidak bisa dibalik', origin.kind;
                    end if;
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
            end $$;
            create trigger ledger_entries_rules before insert on ledger_entries
                for each row execute function ledger_entries_check_insert();

            -- Diperiksa saat commit: kedua sisi transfer, atau pembalikannya, harus lengkap.
            create or replace function ledger_entries_check_pair() returns trigger language plpgsql as $$
            declare pair transfers%rowtype; target bigint; matching int; reversed int;
            begin
                target := coalesce(new.transfer_id, (select transfer_id from ledger_entries where id = new.reverses_entry_id));
                if target is null then
                    return null;
                end if;
                select * into pair from transfers where id = target;
                select count(*) into matching from ledger_entries
                    where transfer_id = target and amount = pair.amount
                    and ((direction = 'keluar' and financial_account_id = pair.from_account_id)
                        or (direction = 'masuk' and financial_account_id = pair.to_account_id));
                if matching <> 2 then
                    raise exception 'transfer harus punya dua entri berpasangan';
                end if;
                select count(*) into reversed from ledger_entries r
                    join ledger_entries leg on leg.id = r.reverses_entry_id
                    where leg.transfer_id = target and r.amount = pair.amount;
                if new.kind = 'pembalik' and reversed <> 2 then
                    raise exception 'pembalikan transfer harus membalik dua entri sama besar';
                end if;
                return null;
            end $$;
            create constraint trigger ledger_entries_pairs after insert on ledger_entries
                deferrable initially deferred for each row execute function ledger_entries_check_pair();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('transfers');
        DB::unprepared('drop function if exists ledger_entries_append_only(); drop function if exists ledger_entries_check_insert(); drop function if exists ledger_entries_check_pair()');
    }
};
