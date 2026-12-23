<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chapter_head_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('regional_id')->index()->constrained('organizations')->restrictOnDelete();
            $table->foreignId('applicant_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->foreignId('member_profile_id')->constrained()->restrictOnDelete();
            $table->text('mandate_basis');
            $table->string('evidence_disk', 32)->nullable();
            $table->string('evidence_path', 255)->nullable();
            $table->string('term_name', 100);
            $table->date('term_starts_on');
            $table->date('term_ends_on');
            $table->string('status', 12)->default('screening');
            $table->foreignId('screened_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('screened_at')->nullable();
            $table->foreignId('moderated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('moderated_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('assignment_id')->nullable()->constrained('board_assignments')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement("alter table chapter_head_claims add constraint chapter_head_claims_status_check check (status in ('screening', 'moderasi', 'disetujui', 'ditolak', 'dibatalkan'))");
        DB::statement("alter table chapter_head_claims add constraint chapter_head_claims_reason_check check (status <> 'ditolak' or length(btrim(coalesce(rejection_reason, ''))) > 0)");
        DB::statement('alter table chapter_head_claims add constraint chapter_head_claims_dates_check check (term_ends_on >= term_starts_on)');
        DB::statement("create unique index chapter_head_claims_one_open on chapter_head_claims (organization_id) where status in ('screening', 'moderasi')");
    }

    public function down(): void
    {
        Schema::dropIfExists('chapter_head_claims');
    }
};
