<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create sequence if not exists member_number_seq');

        Schema::create('member_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 16);
            $table->unsignedBigInteger('organization_id')->index();
            $table->string('organization_type', 16);
            $table->string('full_name', 150);
            $table->string('city', 100);
            $table->unsignedSmallInteger('periods')->nullable();
            $table->string('status', 16)->default('diajukan');
            $table->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('member_profile_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->string('idempotency_key', 100);
            $table->char('request_fingerprint', 64);
            $table->timestampsTz();

            $table->unique(['user_id', 'idempotency_key']);
            $table->foreign(['organization_id', 'organization_type'], 'member_registrations_organization_foreign')
                ->references(['id', 'type'])->on('organizations')->restrictOnDelete();
        });

        Schema::create('chapter_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('regional_id')->index();
            $table->string('regional_type', 16)->default('regional');
            $table->string('name', 150);
            $table->string('region', 100);
            $table->string('head_full_name', 150);
            $table->string('head_city', 100);
            $table->string('mandate_basis', 2000);
            $table->date('term_ends_on');
            $table->string('status', 16)->default('screening');
            $table->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('screened_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('screened_at')->nullable();
            $table->foreignId('moderated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('moderated_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->string('idempotency_key', 100);
            $table->char('request_fingerprint', 64);
            $table->timestampsTz();

            $table->unique(['user_id', 'idempotency_key']);
            $table->foreign(['regional_id', 'regional_type'], 'chapter_registrations_regional_foreign')
                ->references(['id', 'type'])->on('organizations')->restrictOnDelete();
        });

        Schema::create('document_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index()->constrained()->restrictOnDelete();
            $table->string('document', 20);
            $table->string('version', 20);
            $table->string('context', 30);
            $table->unsignedBigInteger('reference_id');
            $table->timestampTz('accepted_at')->useCurrent();

            $table->unique(['context', 'reference_id', 'document']);
        });

        Schema::table('org_members', fn (Blueprint $table) => $table->date('paid_until')->nullable());

        foreach ([
            "member_registrations add constraint member_registrations_type_check check (
                (type = 'privater' and organization_type = 'nasional' and periods is not null and periods in (1, 3, 6, 12))
                or (type = 'anggota_chapter' and organization_type = 'chapter' and periods is null))",
            "member_registrations add constraint member_registrations_status_check check (status in ('diajukan', 'menunggu_bayar', 'disetujui', 'ditolak', 'dibatalkan'))",
            "member_registrations add constraint member_registrations_approved_check check (status <> 'disetujui' or (member_profile_id is not null and reviewed_by is not null))",
            "member_registrations add constraint member_registrations_rejected_check check (status <> 'ditolak' or coalesce(btrim(rejection_reason), '') <> '')",
            'member_registrations add constraint member_registrations_not_self_check check (reviewed_by <> user_id)',
            "chapter_registrations add constraint chapter_registrations_regional_type_check check (regional_type = 'regional')",
            "chapter_registrations add constraint chapter_registrations_status_check check (status in ('screening', 'moderasi', 'menunggu_bayar', 'disetujui', 'ditolak', 'dibatalkan'))",
            "chapter_registrations add constraint chapter_registrations_approved_check check (status <> 'disetujui' or (organization_id is not null and screened_by is not null and moderated_by is not null))",
            "chapter_registrations add constraint chapter_registrations_rejected_check check (status <> 'ditolak' or coalesce(btrim(rejection_reason), '') <> '')",
            'chapter_registrations add constraint chapter_registrations_not_self_check check (screened_by <> user_id and moderated_by <> user_id)',
            "document_acceptances add constraint document_acceptances_context_check check (context in ('registrasi_member', 'registrasi_chapter'))",
            "org_members add constraint org_members_paid_until_check check (paid_until is null or (organization_type = 'nasional' and paid_until >= joined_at))",
        ] as $statement) {
            DB::statement('alter table '.$statement);
        }

        DB::statement("create unique index member_registrations_one_open_per_user on member_registrations (user_id) where status in ('diajukan', 'menunggu_bayar')");
        DB::statement("create unique index chapter_registrations_one_open_per_user on chapter_registrations (user_id) where status in ('screening', 'moderasi', 'menunggu_bayar')");
        DB::statement("create unique index chapter_registrations_one_open_per_name on chapter_registrations (regional_id, lower(name)) where status in ('screening', 'moderasi', 'menunggu_bayar')");

        DB::unprepared(<<<'SQL'
            create or replace function registrations_no_delete() returns trigger language plpgsql as $$
            begin
                raise exception '% tidak boleh dihapus', tg_table_name;
            end $$;
            create trigger member_registrations_no_delete before delete on member_registrations
                for each row execute function registrations_no_delete();
            create trigger chapter_registrations_no_delete before delete on chapter_registrations
                for each row execute function registrations_no_delete();
            create trigger document_acceptances_no_change before update or delete on document_acceptances
                for each row execute function finance_append_only();
            SQL);

        // Penanda versi AD/ART. Versi baru adalah baris baru dengan tanggal berlaku.
        DB::table('rule_settings')->insertOrIgnore(['key' => 'membership.adart_version', 'value' => json_encode('1'), 'effective_from' => '2026-01-01']);
    }

    public function down(): void
    {
        DB::statement('alter table org_members drop constraint org_members_paid_until_check');
        Schema::table('org_members', fn (Blueprint $table) => $table->dropColumn('paid_until'));
        Schema::dropIfExists('document_acceptances');
        Schema::dropIfExists('chapter_registrations');
        Schema::dropIfExists('member_registrations');
        DB::unprepared('drop function if exists registrations_no_delete()');
        DB::statement('drop sequence if exists member_number_seq');
        // rule_settings hanya bertambah; nilai awalnya ikut hilang bersama tabelnya.
    }
};
