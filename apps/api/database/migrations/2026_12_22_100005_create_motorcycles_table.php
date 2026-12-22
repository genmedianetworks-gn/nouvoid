<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('motorcycles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_profile_id')->index()->constrained()->restrictOnDelete();
            $table->string('variant', 80);
            $table->smallInteger('year');
            $table->string('color', 50)->nullable();
            $table->text('modification')->nullable();
            $table->string('photo_path')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();
        });

        DB::statement('alter table motorcycles add constraint motorcycles_year_check check (year between 2000 and 2100)');
    }

    public function down(): void
    {
        Schema::dropIfExists('motorcycles');
    }
};
