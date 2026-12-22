<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->unique();
            $table->timestamp('phone_verified_at')->nullable();
            // Akun yang hanya memakai login sosial tidak punya password.
            $table->string('password')->nullable()->change();
            $table->dropUnique('users_email_unique');
        });

        DB::statement('create unique index users_email_lower_unique on users (lower(email))');
    }

    /** Gagal bila sudah ada akun tanpa password; tangani akun itu dulu. */
    public function down(): void
    {
        DB::statement('drop index users_email_lower_unique');

        Schema::table('users', function (Blueprint $table) {
            $table->unique('email');
            $table->string('password')->nullable(false)->change();
            $table->dropColumn(['phone', 'phone_verified_at']);
        });
    }
};
