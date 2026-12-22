<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('board_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('term_id');
            $table->unsignedBigInteger('position_id');
            $table->boolean('is_head')->default(false);
            $table->foreignId('member_profile_id')->index()->constrained()->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('status', 16)->default('aktif');
            $table->text('mandate_basis')->nullable();
            $table->text('end_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->foreign(['term_id', 'organization_id'], 'board_assignments_term_foreign')
                ->references(['id', 'organization_id'])->on('terms')->restrictOnDelete();
            $table->foreign(['position_id', 'organization_id', 'is_head'], 'board_assignments_position_foreign')
                ->references(['id', 'organization_id', 'is_head'])->on('positions')->restrictOnDelete();
        });

        DB::statement("create unique index board_assignments_one_head on board_assignments (term_id) where is_head and status = 'aktif'");
        DB::statement("create unique index board_assignments_no_double on board_assignments (term_id, position_id, member_profile_id) where status = 'aktif'");
        DB::statement("alter table board_assignments add constraint board_assignments_status_check check (status in ('aktif', 'selesai') and (status = 'aktif') = (ends_on is null))");
        DB::statement('alter table board_assignments add constraint board_assignments_dates_check check (ends_on is null or ends_on >= starts_on)');

        DB::unprepared(<<<'SQL'
            create or replace function board_assignments_keep_history() returns trigger language plpgsql as $$
            begin
                if tg_op = 'UPDATE' and (old.organization_id, old.term_id, old.position_id, old.is_head, old.member_profile_id, old.starts_on)
                    is not distinct from (new.organization_id, new.term_id, new.position_id, new.is_head, new.member_profile_id, new.starts_on) then
                    return new;
                end if;
                raise exception 'riwayat board_assignments tidak boleh dihapus atau diganti';
            end $$;
            create trigger board_assignments_history before update or delete on board_assignments
                for each row execute function board_assignments_keep_history();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('board_assignments');
        DB::unprepared('drop function if exists board_assignments_keep_history()');
    }
};
