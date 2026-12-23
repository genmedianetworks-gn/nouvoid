<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->string('title', 200);
            $table->string('version', 20);
            $table->string('number', 100)->nullable();
            $table->date('issued_on');
            $table->date('valid_until')->nullable();
            $table->string('disk', 32);
            $table->string('path', 255);
            $table->string('mime', 64);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('visibility', 10);
            $table->string('status', 12)->default('draf');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('published_at')->nullable();
            $table->foreignId('replaces_id')->nullable()->constrained('org_documents')->restrictOnDelete();
            $table->timestampsTz();
        });

        DB::statement("alter table org_documents add constraint org_documents_type_check check (type in ('ad_art', 'akta_legalitas', 'izin_ormas', 'imi', 'sk', 'lainnya'))");
        DB::statement("alter table org_documents add constraint org_documents_visibility_check check (visibility in ('publik', 'anggota', 'pengurus'))");
        DB::statement("alter table org_documents add constraint org_documents_status_check check (status in ('draf', 'berlaku', 'digantikan') and (status = 'draf') = (published_at is null))");
        DB::statement('alter table org_documents add constraint org_documents_dates_check check (valid_until is null or valid_until >= issued_on)');
        // Satu versi berlaku untuk jenis pokok; SK dan lainnya boleh banyak (keputusan 6A-9).
        DB::statement("create unique index org_documents_one_current on org_documents (organization_id, type) where status = 'berlaku' and type in ('ad_art', 'akta_legalitas', 'izin_ormas', 'imi')");
        DB::statement("create unique index org_documents_adart_version on org_documents (organization_id, version) where type = 'ad_art'");

        DB::unprepared(<<<'SQL'
            create or replace function org_documents_guard() returns trigger language plpgsql as $$
            begin
                if old.status = 'draf' then
                    return case when tg_op = 'DELETE' then old else new end;
                end if;
                if tg_op = 'UPDATE' and old.status = 'berlaku' and new.status = 'digantikan'
                    and (to_jsonb(new) - 'status' - 'updated_at') = (to_jsonb(old) - 'status' - 'updated_at') then
                    return new;
                end if;
                raise exception 'dokumen yang sudah berlaku tidak bisa diubah atau dihapus';
            end $$;
            create trigger org_documents_keep_versions before update or delete on org_documents
                for each row execute function org_documents_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('org_documents');
        DB::unprepared('drop function if exists org_documents_guard()');
    }
};
