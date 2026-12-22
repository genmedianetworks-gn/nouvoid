<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16);
            $table->unsignedBigInteger('parent_id')->nullable()->index();
            // Diturunkan database dari type, sehingga FK gabungan di bawah menegakkan hierarki.
            $table->string('parent_type', 16)->nullable()
                ->storedAs("case type when 'regional' then 'nasional' when 'chapter' then 'regional' end");
            $table->string('name', 150);
            $table->string('region', 100)->nullable();
            $table->string('status', 20);
            $table->text('status_reason')->nullable();
            $table->string('legal_number', 100)->nullable();
            $table->timestampsTz();

            $table->unique(['id', 'type']);
            $table->unique(['parent_id', 'name']);
            $table->foreign(['parent_id', 'parent_type'], 'organizations_parent_foreign')
                ->references(['id', 'type'])->on('organizations')->restrictOnDelete();
        });

        DB::statement("alter table organizations add constraint organizations_type_check check (type in ('nasional', 'regional', 'chapter'))");
        DB::statement("alter table organizations add constraint organizations_root_check check ((type = 'nasional') = (parent_id is null))");
        DB::statement("alter table organizations add constraint organizations_status_check check (status in ('diajukan', 'menunggu_bayar', 'aktif', 'menunggak', 'ditangguhkan', 'nonaktif'))");
        DB::statement("alter table organizations add constraint organizations_status_reason_check check (status not in ('menunggak', 'ditangguhkan') or coalesce(btrim(status_reason), '') <> '')");
        DB::statement("create unique index organizations_one_national on organizations (type) where type = 'nasional'");
    }

    public function down(): void
    {
        Schema::dropIfExists('organizations');
    }
};
