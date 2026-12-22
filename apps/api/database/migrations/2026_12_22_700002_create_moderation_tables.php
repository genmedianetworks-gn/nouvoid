<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_user_id')->constrained('users')->restrictOnDelete();
            $table->string('target_type', 8);
            $table->unsignedBigInteger('target_id');
            $table->foreignId('target_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->string('reason', 24);
            $table->string('note', 500)->nullable();
            $table->string('status', 8)->default('baru');
            $table->foreignId('handler_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('handled_at')->nullable();
            $table->string('resolution', 16)->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->jsonb('target_snapshot');
            $table->timestampsTz();

            $table->index(['target_type', 'target_id']);
        });
        $this->check('content_reports', 'target', "target_type in ('thread', 'post', 'listing', 'user')");
        $this->check('content_reports', 'status', "status in ('baru', 'ditinjau', 'ditindak', 'ditolak')");
        $this->check('content_reports', 'handled', "(status in ('ditindak', 'ditolak')) = (handled_at is not null)");
        DB::statement("create unique index content_reports_one_open on content_reports (reporter_user_id, target_type, target_id) where status in ('baru', 'ditinjau')");

        Schema::create('user_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blocker_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('blocked_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['blocker_user_id', 'blocked_user_id']);
        });
        $this->check('user_blocks', 'self', 'blocker_user_id <> blocked_user_id');

        Schema::create('content_violations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_profile_id')->constrained()->restrictOnDelete();
            $table->string('target_type', 8);
            $table->unsignedBigInteger('target_id');
            $table->string('category', 24);
            $table->foreignId('report_id')->nullable()->constrained('content_reports')->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->string('revoke_reason', 500)->nullable();

            $table->index(['member_profile_id', 'recorded_at']);
        });
        $this->check('content_violations', 'category', "category in ('kw_diklaim_original', 'spam', 'duplikat', 'clickbait', 'tanpa_harga', 'foto_tanpa_izin', 'lainnya')");
        DB::statement('create unique index content_violations_one_active on content_violations (target_type, target_id) where revoked_at is null');

        Schema::create('posting_restrictions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('until');
            $table->string('reason', 500);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreignId('lifted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('lifted_at')->nullable();
        });

        Schema::create('community_rule_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('version', 20);
            $table->timestampTz('accepted_at');

            $table->unique(['user_id', 'version']);
        });
    }

    public function down(): void
    {
        foreach (['community_rule_acceptances', 'posting_restrictions', 'content_violations', 'user_blocks', 'content_reports'] as $name) {
            Schema::dropIfExists($name);
        }
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
