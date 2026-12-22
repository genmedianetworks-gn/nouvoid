<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tarif iuran regional berbeda per regional; iuran anggota bisa wajib atau tidak per chapter.
        Schema::table('fee_schedules', function (Blueprint $table) {
            $table->foreignId('subject_organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->boolean('is_mandatory')->default(false);
            $table->string('arrears_effect', 16)->default('catat');
            $table->dropUnique(['organization_id', 'purpose', 'effective_from']);
        });
        DB::statement('alter table fee_schedules add constraint fee_schedules_one_per_day unique nulls not distinct (organization_id, purpose, subject_organization_id, effective_from)');
        DB::statement("alter table fee_schedules add constraint fee_schedules_arrears_effect_check check (arrears_effect in ('catat', 'kunci_fitur'))");

        // Menandai pembatasan karena iuran, agar pembayaran tidak memulihkan penangguhan karena sebab lain.
        Schema::table('organizations', fn (Blueprint $table) => $table->string('status_source', 16)->nullable());
        Schema::table('member_profiles', fn (Blueprint $table) => $table->string('status_source', 16)->nullable());
        foreach (['organizations', 'member_profiles'] as $name) {
            DB::statement("alter table {$name} add constraint {$name}_status_source_check check (status_source in ('iuran'))");
        }

        foreach (['org_subscriptions' => ['period_year', 'chapter'], 'regional_dues' => ['period_month', 'regional']] as $name => [$period, $type]) {
            Schema::create($name, function (Blueprint $table) use ($period, $type) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->string('organization_type', 16)->default($type);
                $period === 'period_year' ? $table->unsignedSmallInteger($period) : $table->date($period);
                $table->foreignId('fee_schedule_id')->constrained()->restrictOnDelete();
                $table->bigInteger('amount');
                $table->foreignId('invoice_id')->nullable()->unique()->constrained()->restrictOnDelete();
                $table->timestampTz('due_at');
                $table->string('status', 16)->default('belum_bayar');
                $table->timestampTz('paid_at')->nullable();
                $table->foreignId('waived_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestampTz('waived_at')->nullable();
                $table->string('waiver_reason', 500)->nullable();
                $table->timestampsTz();

                $table->unique(['organization_id', $period]);
                $table->foreign(['organization_id', 'organization_type'])->references(['id', 'type'])->on('organizations')->restrictOnDelete();
            });
            DB::statement("alter table {$name} add constraint {$name}_type_check check (organization_type = '{$type}')");
            DB::statement("alter table {$name} add constraint {$name}_status_check check (status in ('belum_bayar', 'lunas', 'menunggak', 'dibebaskan'))");
            DB::statement("alter table {$name} add constraint {$name}_amount_check check (amount > 0)");
            DB::statement("alter table {$name} add constraint {$name}_waiver_check check (status <> 'dibebaskan' or (waived_by is not null and coalesce(btrim(waiver_reason), '') <> ''))");
        }
        DB::statement('alter table regional_dues add constraint regional_dues_month_check check (extract(day from period_month) = 1)');

        Schema::create('membership_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_profile_id')->constrained()->restrictOnDelete();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('period_year');
            $table->foreignId('fee_schedule_id')->constrained()->restrictOnDelete();
            $table->bigInteger('amount');
            $table->foreignId('invoice_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestampTz('due_at');
            $table->string('arrears_effect', 16);
            $table->string('status', 16)->default('belum_bayar');
            $table->timestampTz('paid_at')->nullable();
            $table->timestampsTz();

            $table->unique(['member_profile_id', 'organization_id', 'period_year']);
        });
        DB::statement("alter table membership_renewals add constraint membership_renewals_status_check check (status in ('belum_bayar', 'lunas', 'kedaluwarsa'))");
        DB::statement("alter table membership_renewals add constraint membership_renewals_effect_check check (arrears_effect in ('catat', 'kunci_fitur'))");

        Schema::create('privater_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_profile_id')->constrained()->restrictOnDelete();
            $table->foreignId('org_member_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('periods');
            $table->string('period_unit', 8);
            $table->foreignId('invoice_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->date('covers_from')->nullable();
            $table->date('covers_to')->nullable();
            $table->string('idempotency_key', 100);
            $table->char('request_fingerprint', 64);
            $table->timestampsTz();

            $table->unique(['member_profile_id', 'idempotency_key']);
        });
        DB::statement("alter table privater_renewals add constraint privater_renewals_periods_check check (periods in (1, 3, 6, 12) and period_unit in ('bulan', 'tahun'))");

        foreach (['org_subscriptions', 'regional_dues', 'membership_renewals', 'privater_renewals'] as $name) {
            DB::statement("create trigger {$name}_no_delete before delete on {$name} for each row execute function registrations_no_delete()");
        }

        // Nilai awal jadwal dan tenggat. Diganti dengan baris baru, bukan dengan mengubah kode.
        foreach ([
            'dues.chapter_issue_on' => '11-01',
            'dues.chapter_due_on' => '01-31',
            'dues.regional_due_day' => 20,
            'dues.member_issue_on' => '01-01',
            'dues.late_issue_min_days' => 7,
            'dues.privater_grace_days' => 7,
            'dues.reupload_days' => 3,
            'dues.regional_suspend_after' => 3,
            'dues.reminder_days_yearly' => 60,
            'dues.reminder_days_monthly' => 7,
        ] as $key => $value) {
            DB::table('rule_settings')->insertOrIgnore(['key' => $key, 'value' => json_encode($value), 'effective_from' => '2026-01-01']);
        }
    }

    public function down(): void
    {
        foreach (['privater_renewals', 'membership_renewals', 'regional_dues', 'org_subscriptions'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('member_profiles', fn (Blueprint $table) => $table->dropColumn('status_source'));
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('status_source'));
        DB::statement('alter table fee_schedules drop constraint fee_schedules_one_per_day');
        DB::statement('alter table fee_schedules drop constraint fee_schedules_arrears_effect_check');
        Schema::table('fee_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('subject_organization_id');
            $table->dropColumn(['is_mandatory', 'arrears_effect']);
            $table->unique(['organization_id', 'purpose', 'effective_from']);
        });
    }
};
