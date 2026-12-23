<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Pendaftaran akun publik dan lupa password (Stage 5B). */
return new class extends Migration
{
    public function up(): void
    {
        // Sebelum kode benar, data pendaftar hanya ada di sini; baris users belum dibuat.
        Schema::create('account_verifications', function (Blueprint $table) {
            $table->id();
            $table->string('email', 255);
            $table->string('purpose', 8);
            $table->string('name', 100)->nullable();
            $table->string('password')->nullable();
            $table->string('consent_version', 20)->nullable();
            $table->string('code_hash');
            $table->smallInteger('attempts')->default(0);
            $table->smallInteger('send_count')->default(0);
            $table->timestampTz('window_started_at');
            $table->timestampTz('last_sent_at');
            $table->timestampTz('expires_at');
            $table->timestampsTz();

            $table->unique(['email', 'purpose']);
        });
        DB::statement("alter table account_verifications add constraint account_verifications_check check (email = lower(email)
            and (purpose = 'reset' or (purpose = 'daftar' and name is not null and password is not null and consent_version is not null)))");

        Schema::table('users', function (Blueprint $table) {
            $table->timestampTz('privacy_accepted_at')->nullable();
            $table->string('privacy_version', 20)->nullable();
        });

        DB::table('rule_settings')->insertOrIgnore([
            ['key' => 'auth.code_ttl_minutes', 'value' => json_encode(15), 'effective_from' => '2026-01-01'],
            ['key' => 'auth.code_max_attempts', 'value' => json_encode(5), 'effective_from' => '2026-01-01'],
        ]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['privacy_accepted_at', 'privacy_version']));
        Schema::dropIfExists('account_verifications');
    }
};
