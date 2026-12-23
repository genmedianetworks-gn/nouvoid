<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Nomor HP peserta umum disimpan utuh; yang ditampilkan hanya 4 angka terakhir.
        Schema::table('event_registrations', fn (Blueprint $table) => $table->string('phone', 20)->nullable());
    }

    public function down(): void
    {
        Schema::table('event_registrations', fn (Blueprint $table) => $table->dropColumn('phone'));
    }
};
