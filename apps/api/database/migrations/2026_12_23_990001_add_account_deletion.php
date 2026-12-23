<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Hapus akun: penanda pengajuan 14 hari dan akun yang sudah dianonimkan, serta kode 'hapus'. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestampTz('deletion_requested_at')->nullable();
            $table->timestampTz('deletion_scheduled_for')->nullable()->index();
            $table->timestampTz('deleted_at')->nullable();
        });
        $this->check("purpose in ('reset', 'hapus') or (purpose = 'daftar' and name is not null and password is not null and consent_version is not null)");
    }

    public function down(): void
    {
        DB::table('account_verifications')->where('purpose', 'hapus')->delete();
        $this->check("purpose = 'reset' or (purpose = 'daftar' and name is not null and password is not null and consent_version is not null)");
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['deletion_requested_at', 'deletion_scheduled_for', 'deleted_at']));
    }

    private function check(string $rule): void
    {
        DB::statement('alter table account_verifications drop constraint account_verifications_check');
        DB::statement("alter table account_verifications add constraint account_verifications_check check (email = lower(email) and ({$rule}))");
    }
};
