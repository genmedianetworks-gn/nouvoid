<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Mode boleh berubah hanya selama belum ada satu pun pendaftaran; penyelenggara tetap tidak bisa diubah.
        $this->replaceCheck('events', 'events_mode_check', "mode in ('gratis', 'berbayar')");
        DB::unprepared(<<<'SQL'
            create or replace function events_guard() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'event tidak boleh dihapus';
                end if;
                if row(new.organization_id, new.organization_type) is distinct from row(old.organization_id, old.organization_type) then
                    raise exception 'penyelenggara event tidak bisa diubah';
                end if;
                if new.mode <> old.mode and exists (select 1 from event_registrations where event_id = old.id) then
                    raise exception 'mode event tidak bisa diubah setelah ada pendaftar';
                end if;
                return new;
            end $$;
            SQL);

        Schema::create('event_paid_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 500);
            $table->string('ticket_plan', 1000);
            $table->string('status', 12)->default('diajukan');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestampsTz();
        });
        DB::statement("alter table event_paid_requests add constraint event_paid_requests_check check (status in ('diajukan', 'disetujui', 'ditolak', 'ditarik')
            and (status not in ('disetujui', 'ditolak') or (decided_by is not null and decided_at is not null and decided_by <> requested_by)))");
        DB::statement("create unique index event_paid_requests_one_open on event_paid_requests (event_id) where status in ('diajukan', 'disetujui')");

        Schema::create('ticket_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->index()->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->bigInteger('price');
            $table->integer('quota');
            $table->integer('seats_taken')->default(0);
            $table->integer('payment_hours');
            $table->timestampTz('sales_start_at');
            $table->timestampTz('sales_end_at');
            $table->string('status', 8)->default('tutup');
            $table->timestampsTz();
        });
        DB::statement("alter table ticket_types add constraint ticket_types_check check (price > 0 and quota > 0 and seats_taken >= 0 and seats_taken <= quota
            and payment_hours between 1 and 168 and sales_end_at > sales_start_at and status in ('tutup', 'dibuka'))");
        DB::statement('create unique index ticket_types_one_name on ticket_types (event_id, lower(name))');
        DB::unprepared(<<<'SQL'
            create or replace function ticket_types_paid_only() returns trigger language plpgsql as $$
            begin
                if not exists (select 1 from events where id = new.event_id and mode = 'berbayar') then
                    raise exception 'jenis tiket hanya untuk event berbayar';
                end if;
                return new;
            end $$;
            create trigger ticket_types_rules before insert or update on ticket_types
                for each row execute function ticket_types_paid_only();
            SQL);

        // Tiket adalah pendaftaran: satu pesanan, satu tiket, satu invoice.
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->foreignId('ticket_type_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignId('buyer_user_id')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->bigInteger('price')->nullable();
            $table->timestampTz('hold_expires_at')->nullable();
            $table->timestampTz('policy_accepted_at')->nullable();
        });
        $this->replaceCheck('event_registrations', 'event_registrations_status_check', "(status <> 'hadir' or checked_in_at is not null) and (
            (ticket_type_id is null and status in ('terdaftar', 'hadir', 'batal'))
            or (ticket_type_id is not null and status in ('menunggu_bayar', 'lunas', 'hadir', 'batal', 'dikembalikan')
                and buyer_user_id is not null and price > 0 and hold_expires_at is not null and policy_accepted_at is not null))");
        $this->replaceCheck('event_registrations', 'event_registrations_identity_check',
            'ticket_type_id is not null or member_profile_id is not null or purged_at is not null or (guest_name is not null and phone_hash is not null)');
    }

    /** Ditolak database bila sudah ada tiket; rollback hanya untuk database tanpa transaksi tiket. */
    public function down(): void
    {
        $this->replaceCheck('event_registrations', 'event_registrations_status_check',
            "status in ('terdaftar', 'hadir', 'batal') and (status <> 'hadir' or checked_in_at is not null)");
        $this->replaceCheck('event_registrations', 'event_registrations_identity_check',
            'member_profile_id is not null or purged_at is not null or (guest_name is not null and phone_hash is not null)');
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ticket_type_id');
            $table->dropConstrainedForeignId('buyer_user_id');
            $table->dropConstrainedForeignId('invoice_id');
            $table->dropColumn(['price', 'hold_expires_at', 'policy_accepted_at']);
        });
        Schema::dropIfExists('ticket_types');
        Schema::dropIfExists('event_paid_requests');
        $this->replaceCheck('events', 'events_mode_check', "mode = 'gratis'");
        DB::unprepared(<<<'SQL'
            drop function if exists ticket_types_paid_only();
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
            SQL);
    }

    private function replaceCheck(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} drop constraint {$name}");
        DB::statement("alter table {$table} add constraint {$name} check ({$expression})");
    }
};
