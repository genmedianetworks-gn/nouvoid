<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_reversals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('ledger_entry_id')->constrained()->restrictOnDelete();
            $table->bigInteger('amount');
            $table->string('reason', 500);
            $table->foreignId('submitter_user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 16)->default('diajukan');
            $table->boolean('requires_unanimous')->default(false);
            $table->bigInteger('threshold_snapshot')->nullable();
            $table->smallInteger('min_approvals')->nullable();
            $table->timestampTz('voting_deadline_at')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at')->nullable();
            $table->string('idempotency_key', 100);
            $table->char('request_fingerprint', 64);
            $table->timestampsTz();

            $table->unique(['submitter_user_id', 'idempotency_key']);
        });
        DB::statement('alter table ledger_reversals add constraint ledger_reversals_amount_check check (amount > 0)');
        DB::statement("alter table ledger_reversals add constraint ledger_reversals_status_check check (
            status in ('diajukan', 'disetujui', 'ditolak', 'dibatalkan', 'tercatat')
            and (status = 'tercatat') = (recorded_at is not null and recorded_by is not null))");
        DB::statement("create unique index ledger_reversals_one_open on ledger_reversals (ledger_entry_id) where status not in ('ditolak', 'dibatalkan')");

        Schema::create('expense_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('reversal_id')->nullable()->constrained('ledger_reversals')->restrictOnDelete();
            $table->foreignId('board_assignment_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_profile_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->index()->constrained()->restrictOnDelete();
            $table->string('decision', 8)->nullable();
            $table->string('source', 8)->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('excused_at')->nullable();
            $table->string('excused_reason', 500)->nullable();
            $table->foreignId('excused_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['expense_id', 'member_profile_id']);
            $table->unique(['reversal_id', 'member_profile_id']);
        });
        DB::statement('alter table expense_approvals add constraint expense_approvals_subject_check check (num_nonnulls(expense_id, reversal_id) = 1)');
        DB::statement("alter table expense_approvals add constraint expense_approvals_decision_check check (
            (decision is null and source is null and decided_at is null)
            or (decision in ('setuju', 'tolak') and source in ('aktif', 'otomatis') and decided_at is not null and excused_at is null
                and (decision = 'setuju' or (source = 'aktif' and reason is not null))))");

        DB::unprepared(<<<'SQL'
            create or replace function expense_approvals_guard() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'suara tidak boleh dihapus';
                end if;
                if old.decision is not null or old.excused_at is not null then
                    raise exception 'suara ini sudah diputuskan';
                end if;
                if row(new.expense_id, new.reversal_id, new.board_assignment_id, new.member_profile_id, new.user_id)
                    is distinct from row(old.expense_id, old.reversal_id, old.board_assignment_id, old.member_profile_id, old.user_id) then
                    raise exception 'daftar penyetuju sudah dibekukan';
                end if;
                return new;
            end $$;
            create trigger expense_approvals_no_tamper before update or delete on expense_approvals
                for each row execute function expense_approvals_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_approvals');
        Schema::dropIfExists('ledger_reversals');
        DB::unprepared('drop function if exists expense_approvals_guard()');
    }
};
