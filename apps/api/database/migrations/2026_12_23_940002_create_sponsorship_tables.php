<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sponsorship_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->bigInteger('min_amount');
            $table->jsonb('benefits');
            $table->integer('quota');
            $table->integer('slots_taken')->default(0);
            $table->timestampsTz();
        });
        DB::statement('alter table sponsorship_tiers add constraint sponsorship_tiers_value_check check (min_amount > 0 and quota > 0 and slots_taken >= 0 and slots_taken <= quota)');
        DB::statement('create unique index sponsorship_tiers_one_name on sponsorship_tiers (event_id, lower(name))');

        Schema::create('sponsorships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('tier_id')->index()->constrained('sponsorship_tiers')->restrictOnDelete();
            $table->foreignId('partner_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('sponsor_user_id')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->string('sponsor_name', 150);
            $table->string('sponsor_email', 254)->nullable();
            $table->foreignId('linked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('linked_at')->nullable();
            $table->timestampTz('report_notified_at')->nullable();
            $table->string('kind', 12);
            $table->bigInteger('committed_amount');
            $table->bigInteger('received_amount')->default(0);
            $table->string('status', 20)->default('penawaran');
            $table->boolean('surplus_transfer_allowed')->default(true);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestampsTz();
        });
        DB::statement("alter table sponsorships add constraint sponsorships_value_check check (kind in ('dana', 'barang_jasa')
            and committed_amount > 0 and received_amount >= 0 and received_amount <= committed_amount
            and status in ('penawaran', 'disepakati', 'ditagih', 'diterima_sebagian', 'lunas', 'batal')
            and (approved_by is null) = (approved_at is null) and (approved_by is null or approved_by <> recorded_by)
            and (status in ('penawaran', 'batal') or approved_by is not null))");

        Schema::create('sponsorship_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sponsorship_id')->index()->constrained()->restrictOnDelete();
            $table->bigInteger('value');
            $table->string('description', 500);
            $table->date('received_on');
            $table->string('disk', 32)->nullable();
            $table->string('path')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });
        DB::statement('alter table sponsorship_receipts add constraint sponsorship_receipts_value_check check (value > 0)');

        Schema::create('sponsorship_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sponsorship_id')->index()->constrained()->restrictOnDelete();
            $table->string('disk', 32);
            $table->string('path');
            $table->string('mime', 32);
            $table->integer('size_bytes');
            $table->char('sha256', 64);
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('sponsorship_deliverables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sponsorship_id')->index()->constrained()->restrictOnDelete();
            $table->string('description', 200);
            $table->string('status', 16)->default('belum');
            $table->string('disk', 32)->nullable();
            $table->string('path')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("alter table sponsorship_deliverables add constraint sponsorship_deliverables_check check (status in ('belum', 'dipenuhi', 'tidak_dipenuhi')
            and (status = 'belum' or (decided_by is not null and decided_at is not null))
            and (status <> 'dipenuhi' or path is not null)
            and (status <> 'tidak_dipenuhi' or (note is not null and btrim(note) <> '')))");

        DB::unprepared(<<<'SQL'
            create or replace function sponsorships_no_delete() returns trigger language plpgsql as $$
            begin
                raise exception '% tidak boleh dihapus', tg_table_name;
            end $$;
            create trigger sponsorships_keep before delete on sponsorships for each row execute function sponsorships_no_delete();
            create trigger sponsorship_receipts_no_change before update or delete on sponsorship_receipts
                for each row execute function ledger_entries_append_only();
            create trigger sponsorship_agreements_no_change before update or delete on sponsorship_agreements
                for each row execute function ledger_entries_append_only();
            SQL);
    }

    public function down(): void
    {
        foreach (['sponsorship_deliverables', 'sponsorship_agreements', 'sponsorship_receipts', 'sponsorships', 'sponsorship_tiers'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('drop function if exists sponsorships_no_delete()');
    }
};
