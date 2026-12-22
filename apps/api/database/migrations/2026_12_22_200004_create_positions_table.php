<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('positions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('organization_type', 16);
            $table->unsignedBigInteger('org_unit_id')->nullable();
            $table->string('name', 100);
            $table->string('level', 8);
            $table->smallInteger('sort_order')->default(0);
            $table->unsignedBigInteger('role_id')->nullable();
            $table->boolean('is_head')->default(false);
            $table->string('status', 16)->default('aktif');
            $table->timestampsTz();

            $table->unique(['id', 'organization_id', 'is_head']);
            $table->foreign(['organization_id', 'organization_type'], 'positions_organization_foreign')
                ->references(['id', 'type'])->on('organizations')->restrictOnDelete();
            $table->foreign(['org_unit_id', 'organization_id'], 'positions_unit_foreign')
                ->references(['id', 'organization_id'])->on('org_units')->restrictOnDelete();
            $table->foreign(['role_id', 'organization_type', 'is_head'], 'positions_role_foreign')
                ->references(['id', 'organization_type', 'is_head'])->on('roles')->restrictOnDelete();
        });

        DB::statement('create unique index positions_name_unique on positions (organization_id, coalesce(org_unit_id, 0), lower(name))');
        DB::statement("alter table positions add constraint positions_level_check check (level in ('inti', 'divisi') and (level = 'divisi') = (org_unit_id is not null))");
        DB::statement('alter table positions add constraint positions_head_check check (role_id is not null or not is_head)');
        DB::statement("alter table positions add constraint positions_status_check check (status in ('aktif', 'nonaktif'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('positions');
    }
};
