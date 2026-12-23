<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('decisions', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->string('decider_level', 10);
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->string('subject_label', 200);
            $table->foreignId('affected_user_id')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->text('basis');
            $table->string('evidence_disk', 32)->nullable();
            $table->string('evidence_path', 255)->nullable();
            // Keadaan sebelum keputusan, dipakai bila banding memulihkannya.
            $table->jsonb('context')->nullable();
            $table->foreignId('decided_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at');
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id']);
        });
        DB::statement("alter table decisions add constraint decisions_type_check check (type in ('penolakan_ketua', 'penangguhan', 'pencabutan_mitra', 'hasil_pemilihan', 'lainnya'))");
        DB::statement("alter table decisions add constraint decisions_level_check check (decider_level in ('nasional', 'regional'))");
        DB::statement('alter table decisions add constraint decisions_basis_check check (length(btrim(basis)) > 0)');
        DB::statement('alter table decisions add constraint decisions_dates_check check (effective_until is null or effective_until >= effective_from)');

        Schema::create('appeals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('decision_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('appellant_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->string('status', 12)->default('diajukan');
            $table->foreignId('reviewer_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('review_note')->nullable();
            $table->text('restoration')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("alter table appeals add constraint appeals_status_check check (status in ('diajukan', 'dikabulkan', 'ditolak') and (status = 'diajukan') = (reviewer_user_id is null) and (status = 'diajukan') = (decided_at is null))");

        DB::unprepared(<<<'SQL'
            create or replace function decisions_append_only() returns trigger language plpgsql as $$
            begin
                raise exception 'decisions hanya bertambah';
            end $$;
            create trigger decisions_no_change before update or delete on decisions
                for each row execute function decisions_append_only();

            create or replace function appeals_guard() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'banding tidak bisa dihapus';
                end if;
                if tg_op = 'UPDATE' and old.status <> 'diajukan' then
                    raise exception 'banding yang sudah diputus tidak bisa diubah';
                end if;
                if new.reviewer_user_id is not null and (new.reviewer_user_id = new.appellant_user_id
                    or exists (select 1 from decisions where id = new.decision_id and decided_by = new.reviewer_user_id)) then
                    raise exception 'appeals_reviewer_not_decider: peninjau tidak boleh pengambil keputusan atau pengaju';
                end if;
                return new;
            end $$;
            create trigger appeals_rules before insert or update or delete on appeals
                for each row execute function appeals_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('appeals');
        Schema::dropIfExists('decisions');
        DB::unprepared('drop function if exists appeals_guard(); drop function if exists decisions_append_only()');
    }
};
