<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->string('kind', 16)->default('keuangan');
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->integer('version');
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->bigInteger('income')->nullable();
            $table->bigInteger('subsidy')->nullable();
            $table->bigInteger('expense')->nullable();
            $table->bigInteger('balance')->nullable();
            $table->jsonb('snapshot')->nullable();
            $table->string('visibility', 8)->default('publik');
            $table->string('status', 8)->default('draf');
            $table->string('revision_reason', 500)->nullable();
            $table->foreignId('composed_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();

            $table->unique(['event_id', 'version']);
        });
        DB::statement("alter table org_reports add constraint org_reports_value_check check (kind = 'keuangan' and visibility = 'publik' and version > 0
            and (version = 1 or revision_reason is not null))");
        DB::statement("alter table org_reports add constraint org_reports_status_check check (status in ('draf', 'terbit')
            and (status = 'terbit') = (snapshot is not null and published_at is not null and published_by is not null
                and num_nulls(income, subsidy, expense, balance, period_start, period_end) = 0))");
        DB::statement("create unique index org_reports_one_draft on org_reports (event_id) where status = 'draf'");

        DB::unprepared(<<<'SQL'
            create or replace function org_reports_frozen() returns trigger language plpgsql as $$
            begin
                if old.status = 'terbit' then
                    raise exception 'laporan terbit tidak bisa diubah';
                end if;
                if tg_op = 'DELETE' then
                    return old;
                end if;
                return new;
            end $$;
            create trigger org_reports_no_change before update or delete on org_reports
                for each row execute function org_reports_frozen();

            create or replace function events_reported_needs_report() returns trigger language plpgsql as $$
            begin
                if new.status = 'dilaporkan' and not exists (select 1 from org_reports where event_id = new.id and status = 'terbit') then
                    raise exception 'event dilaporkan hanya setelah laporan terbit';
                end if;
                return new;
            end $$;
            create trigger events_reported before insert or update on events
                for each row execute function events_reported_needs_report();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists events_reported on events; drop function if exists events_reported_needs_report()');
        Schema::dropIfExists('org_reports');
        DB::unprepared('drop function if exists org_reports_frozen()');
    }
};
