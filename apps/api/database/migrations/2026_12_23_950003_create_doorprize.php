<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_prizes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->index()->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->integer('quantity');
            $table->string('source', 10);
            $table->foreignId('sponsorship_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('expense_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('donor_name', 120)->nullable();
            $table->bigInteger('estimated_value')->nullable();
            $table->string('draw_method', 8);
            $table->string('status', 12)->default('siap');
            $table->string('void_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement("alter table event_prizes add constraint event_prizes_check check (quantity > 0
            and source in ('sponsor', 'panitia', 'sumbangan') and draw_method in ('aplikasi', 'manual')
            and status in ('siap', 'sudah_diundi', 'diterima', 'gugur')
            and (source = 'sponsor') = (sponsorship_id is not null)
            and (source = 'panitia' or expense_id is null)
            and (estimated_value is null or estimated_value >= 0)
            and (status <> 'gugur' or void_reason is not null))");

        Schema::create('prize_draws', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prize_id')->constrained('event_prizes')->restrictOnDelete();
            $table->foreignId('event_id')->index()->constrained()->restrictOnDelete();
            $table->integer('unit_no');
            $table->integer('attempt');
            $table->string('method', 8);
            $table->foreignId('drawn_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('drawn_at');
            // Hanya id pendaftaran; nama tamu dibaca saat ditampilkan agar bisa dihapus setelah masa simpan.
            $table->jsonb('eligible_ids');
            $table->integer('eligible_count');
            $table->string('seed', 64)->nullable();
            $table->foreignId('winner_registration_id')->constrained('event_registrations')->restrictOnDelete();
            $table->string('outcome', 12)->default('menunggu');
            $table->foreignId('outcome_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('outcome_at')->nullable();
            $table->string('redraw_reason', 500)->nullable();
            $table->string('idempotency_key', 100);
            $table->string('request_fingerprint', 64);
        });
        DB::statement("alter table prize_draws add constraint prize_draws_check check (unit_no > 0 and attempt > 0
            and method in ('aplikasi', 'manual') and (method = 'aplikasi') = (seed is not null)
            and eligible_count > 0 and jsonb_array_length(eligible_ids) = eligible_count
            and eligible_ids @> to_jsonb(winner_registration_id)
            and outcome in ('menunggu', 'diterima', 'tidak_hadir')
            and (outcome = 'menunggu') = (outcome_by is null and outcome_at is null)
            and (outcome <> 'tidak_hadir' or redraw_reason is not null))");
        DB::statement('create unique index prize_draws_attempt on prize_draws (prize_id, unit_no, attempt)');
        DB::statement("create unique index prize_draws_one_holder on prize_draws (prize_id, unit_no) where outcome <> 'tidak_hadir'");
        DB::statement("create unique index prize_draws_one_win on prize_draws (event_id, winner_registration_id) where outcome <> 'tidak_hadir'");
        DB::statement('create unique index prize_draws_key on prize_draws (prize_id, idempotency_key)');

        DB::unprepared(<<<'SQL'
            create or replace function prize_draws_guard() returns trigger language plpgsql as $$
            declare prize event_prizes%rowtype;
            begin
                if tg_op = 'DELETE' then
                    raise exception 'undian tidak boleh dihapus';
                end if;
                if tg_op = 'UPDATE' then
                    if old.outcome <> 'menunggu' or (to_jsonb(new) - array['outcome', 'outcome_by', 'outcome_at', 'redraw_reason'])
                        <> (to_jsonb(old) - array['outcome', 'outcome_by', 'outcome_at', 'redraw_reason']) then
                        raise exception 'undian tidak bisa diubah';
                    end if;
                    return new;
                end if;
                select * into prize from event_prizes where id = new.prize_id;
                if prize.event_id <> new.event_id or new.unit_no > prize.quantity or prize.status = 'gugur' then
                    raise exception 'undian tidak sesuai hadiah';
                end if;
                if not exists (select 1 from event_registrations where id = new.winner_registration_id
                    and event_id = new.event_id and checked_in_at is not null) then
                    raise exception 'pemenang harus sudah check-in';
                end if;
                return new;
            end $$;
            create trigger prize_draws_rules before insert or update or delete on prize_draws
                for each row execute function prize_draws_guard();

            -- Sumber hadiah beku setelah diundi, dan jumlahnya tidak boleh di bawah unit yang sudah diundi.
            create or replace function event_prizes_guard() returns trigger language plpgsql as $$
            declare drawn int;
            begin
                select max(unit_no) into drawn from prize_draws where prize_id = old.id;
                if tg_op = 'DELETE' then
                    if drawn is not null then
                        raise exception 'hadiah yang sudah diundi tidak boleh dihapus';
                    end if;
                    return old;
                end if;
                if new.event_id <> old.event_id or (drawn is not null and (new.quantity < drawn
                    or row(new.source, new.sponsorship_id, new.draw_method) is distinct from row(old.source, old.sponsorship_id, old.draw_method))) then
                    raise exception 'hadiah yang sudah diundi tidak bisa diubah';
                end if;
                return new;
            end $$;
            create trigger event_prizes_rules before update or delete on event_prizes
                for each row execute function event_prizes_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('prize_draws');
        Schema::dropIfExists('event_prizes');
        DB::unprepared('drop function if exists prize_draws_guard(); drop function if exists event_prizes_guard()');
    }
};
