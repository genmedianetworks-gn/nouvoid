<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 16)->default('draf');
            $table->timestampsTz();

            $table->unique(['id', 'organization_id']);
        });

        DB::statement('alter table terms add constraint terms_dates_check check (ends_on >= starts_on)');
        DB::statement("alter table terms add constraint terms_status_check check (status in ('draf', 'pemilihan', 'aktif', 'selesai'))");
        // Satu periode berjalan per organisasi; 'pemilihan' adalah periode lama dalam status quo.
        DB::statement("create unique index terms_one_running_per_organization on terms (organization_id) where status in ('aktif', 'pemilihan')");
    }

    public function down(): void
    {
        Schema::dropIfExists('terms');
    }
};
