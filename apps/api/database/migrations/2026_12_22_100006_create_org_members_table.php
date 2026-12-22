<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_profile_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('organization_id')->index();
            $table->string('organization_type', 16);
            $table->date('joined_at');
            $table->date('left_at')->nullable();
            $table->string('status', 16);
            $table->timestampsTz();

            $table->foreign(['organization_id', 'organization_type'], 'org_members_organization_foreign')
                ->references(['id', 'type'])->on('organizations')->restrictOnDelete();
        });

        // Regional tidak punya anggota langsung; privater tercatat di nasional.
        DB::statement("alter table org_members add constraint org_members_organization_type_check check (organization_type in ('chapter', 'nasional'))");
        DB::statement('alter table org_members add constraint org_members_dates_check check (left_at is null or left_at >= joined_at)');
        DB::statement("alter table org_members add constraint org_members_status_check check (status in ('aktif', 'keluar') and (status = 'aktif') = (left_at is null))");
        // Keputusan pemilik (2026-12-22): anggota hanya aktif di satu tempat.
        DB::statement('create unique index org_members_one_active_per_member on org_members (member_profile_id) where left_at is null');

        DB::unprepared(<<<'SQL'
            create or replace function org_members_keep_history() returns trigger language plpgsql as $$
            begin
                raise exception 'riwayat org_members tidak boleh dihapus';
            end $$;
            create trigger org_members_no_delete before delete on org_members
                for each row execute function org_members_keep_history();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('org_members');
        DB::unprepared('drop function if exists org_members_keep_history()');
    }
};
