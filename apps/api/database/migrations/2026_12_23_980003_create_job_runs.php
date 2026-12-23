<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Catatan terakhir tiap pekerjaan terjadwal, supaya yang gagal atau tidak jalan terlihat. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_runs', function (Blueprint $table) {
            $table->string('name', 80)->primary();
            $table->timestampTz('last_started_at')->nullable();
            $table->timestampTz('last_success_at')->nullable();
            $table->timestampTz('last_failed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_runs');
    }
};
