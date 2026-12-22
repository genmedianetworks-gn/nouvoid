<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 100);
            $table->string('organization_type', 16);
            $table->boolean('is_head')->default(false);
            $table->string('unit_function', 20)->nullable();
            $table->timestampsTz();

            // Sasaran FK gabungan dari positions: tingkat role harus sama dengan tingkat jabatan.
            $table->unique(['id', 'organization_type', 'is_head']);
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->string('permission', 60);
            $table->string('scope', 8);
            $table->primary(['role_id', 'permission', 'scope']);
        });

        DB::statement("alter table roles add constraint roles_organization_type_check check (organization_type in ('nasional', 'regional', 'chapter'))");
        DB::statement("alter table roles add constraint roles_unit_function_check check (unit_function in ('mitra', 'keuangan', 'acara', 'lainnya'))");
        DB::statement("alter table role_permissions add constraint role_permissions_permission_check check (permission in (
            'org.view_status_reason', 'units.manage', 'positions.manage', 'terms.manage', 'assignments.manage',
            'chapter_heads.recognize', 'members.manage', 'payments.verify', 'cash.record', 'reports.publish',
            'partners.review_documents', 'partners.approve_material'))");
        DB::statement("alter table role_permissions add constraint role_permissions_scope_check check (scope in ('sendiri', 'anak', 'turunan'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('roles');
    }
};
