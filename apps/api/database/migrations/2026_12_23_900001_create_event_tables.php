<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->string('organization_type', 16);
            $table->string('type', 16);
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->string('location', 200);
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->integer('quota')->nullable();
            $table->integer('seats_taken')->default(0);
            $table->string('mode', 8)->default('gratis');
            $table->string('status', 16)->default('draf');
            $table->string('cancel_reason', 500)->nullable();
            // Kapan selesai atau dibatalkan; awal hitungan masa simpan data peserta umum.
            $table->timestampTz('closed_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->foreign(['organization_id', 'organization_type'], 'events_organization_foreign')
                ->references(['id', 'type'])->on('organizations')->restrictOnDelete();
        });
        $this->check('events', 'type', "type in ('kopdar', 'touring', 'bakti_sosial', 'event_nasional', 'lainnya')");
        $this->check('events', 'national', "type <> 'event_nasional' or organization_type = 'nasional'");
        $this->check('events', 'schedule', 'ends_at > starts_at');
        $this->check('events', 'quota', '(quota is null or quota > 0) and seats_taken >= 0 and (quota is null or seats_taken <= quota)');
        $this->check('events', 'mode', "mode = 'gratis'");
        $this->check('events', 'status', "status in ('draf', 'dibuka', 'berjalan', 'selesai', 'dibatalkan', 'dilaporkan')");

        Schema::create('event_committees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_profile_id')->index()->constrained()->restrictOnDelete();
            $table->string('role', 16);
            $table->string('section_name', 100)->nullable();
            $table->foreignId('added_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        $this->check('event_committees', 'role', "role in ('ketua_panitia', 'bendahara', 'seksi')");
        DB::statement('create unique index event_committees_one_role_per_member on event_committees (event_id, member_profile_id) where removed_at is null');
        DB::statement("create unique index event_committees_one_holder on event_committees (event_id, role) where removed_at is null and role <> 'seksi'");

        Schema::create('event_budget_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->string('category', 60);
            $table->bigInteger('planned_amount');
            $table->string('note', 500)->nullable();
            $table->timestampsTz();
        });
        $this->check('event_budget_lines', 'amount', 'planned_amount >= 0');
        DB::statement('create unique index event_budget_lines_one_per_category on event_budget_lines (event_id, lower(category))');

        Schema::create('event_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('member_profile_id')->nullable()->index()->constrained()->restrictOnDelete();
            // Data peserta umum. HMAC untuk mencegah daftar ganda; kolom phone menyusul di 900005.
            $table->string('guest_name', 150)->nullable();
            $table->char('phone_hash', 64)->nullable();
            $table->char('phone_last4', 4)->nullable();
            // Nama yang boleh tetap tersimpan di daftar hadir setelah data pribadi dihapus.
            $table->string('display_name', 150);
            $table->string('status', 16)->default('terdaftar');
            $table->char('qr_nonce', 32);
            $table->timestampTz('consented_at');
            $table->timestampTz('checked_in_at')->nullable();
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('checkin_method', 8)->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampTz('purged_at')->nullable();
            $table->string('idempotency_key', 100);
            $table->char('request_fingerprint', 64);
            $table->timestampsTz();

            $table->unique(['event_id', 'idempotency_key']);
        });
        $this->check('event_registrations', 'status', "status in ('terdaftar', 'hadir', 'batal') and (status <> 'hadir' or checked_in_at is not null)");
        $this->check('event_registrations', 'identity', 'member_profile_id is not null or purged_at is not null or (guest_name is not null and phone_hash is not null)');
        $this->check('event_registrations', 'method', "checkin_method is null or checkin_method in ('qr', 'manual')");
        DB::statement("create unique index event_registrations_one_per_member on event_registrations (event_id, member_profile_id) where status <> 'batal'");
        DB::statement("create unique index event_registrations_one_per_phone on event_registrations (event_id, phone_hash) where status <> 'batal'");

        DB::unprepared(<<<'SQL'
            create or replace function events_guard() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'event tidak boleh dihapus';
                end if;
                if row(new.organization_id, new.organization_type, new.mode) is distinct from row(old.organization_id, old.organization_type, old.mode) then
                    raise exception 'penyelenggara dan mode event tidak bisa diubah';
                end if;
                return new;
            end $$;
            create trigger events_no_tamper before update or delete on events for each row execute function events_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('event_registrations');
        Schema::dropIfExists('event_budget_lines');
        Schema::dropIfExists('event_committees');
        Schema::dropIfExists('events');
        DB::unprepared('drop function if exists events_guard()');
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
