<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('function', 20);
            $table->string('status', 16)->default('aktif');
            $table->timestampsTz();

            $table->unique(['id', 'organization_id']);
        });

        DB::statement('create unique index org_units_name_unique on org_units (organization_id, lower(name))');
        DB::statement("alter table org_units add constraint org_units_function_check check (function in ('mitra', 'keuangan', 'acara', 'lainnya'))");
        DB::statement("alter table org_units add constraint org_units_status_check check (status in ('aktif', 'nonaktif'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('org_units');
    }
};
