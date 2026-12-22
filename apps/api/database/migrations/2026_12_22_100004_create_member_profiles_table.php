<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->string('full_name', 150);
            $table->string('member_number', 32)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('photo_path')->nullable();
            $table->date('joined_at')->nullable();
            $table->string('type', 16);
            $table->string('status', 16);
            $table->timestampsTz();
        });

        DB::statement('create unique index member_profiles_member_number_unique on member_profiles (upper(member_number))');
        DB::statement("alter table member_profiles add constraint member_profiles_type_check check (type in ('anggota_chapter', 'privater'))");
        DB::statement("alter table member_profiles add constraint member_profiles_status_check check (status in ('pending', 'aktif', 'ditangguhkan', 'nonaktif'))");
        DB::statement("alter table member_profiles add constraint member_profiles_number_when_active check (status <> 'aktif' or member_number is not null)");
    }

    public function down(): void
    {
        Schema::dropIfExists('member_profiles');
    }
};
