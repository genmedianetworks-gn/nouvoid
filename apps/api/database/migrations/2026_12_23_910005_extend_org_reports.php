<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** org_reports kini juga memuat laporan organisasi per periode. Laporan event tidak berubah. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('org_reports', function (Blueprint $table) {
            $table->text('narrative')->nullable();
        });
        DB::statement('alter table org_reports alter column event_id drop not null');
        DB::statement('alter table org_reports alter column visibility type varchar(12)');
        $this->replaceCheck('org_reports_value_check', "version > 0 and (version = 1 or revision_reason is not null)
            and kind in ('keuangan', 'kegiatan', 'kepengurusan') and visibility in ('publik', 'anggota', 'organisasi')
            and (event_id is null or (kind = 'keuangan' and visibility = 'publik'))
            and (event_id is not null or (period_start is not null and period_end is not null and period_start <= period_end
                and (kind = 'keuangan') = (visibility = 'publik')))");
        $this->replaceCheck('org_reports_status_check', "status in ('draf', 'terbit')
            and (status = 'terbit') = (snapshot is not null and published_at is not null and published_by is not null)
            and (status <> 'terbit' or kind <> 'keuangan' or num_nulls(income, subsidy, expense, balance, period_start, period_end) = 0)");
        DB::statement('create unique index org_reports_series_version on org_reports (organization_id, kind, period_start, period_end, version) where event_id is null');
        DB::statement("create unique index org_reports_series_draft on org_reports (organization_id, kind, period_start, period_end) where event_id is null and status = 'draf'");
    }

    /** Gagal bila sudah ada laporan organisasi terbit; laporan terbit tidak boleh dibuang. */
    public function down(): void
    {
        DB::statement('drop index org_reports_series_version');
        DB::statement('drop index org_reports_series_draft');
        DB::statement('delete from org_reports where event_id is null');
        $this->replaceCheck('org_reports_value_check', "kind = 'keuangan' and visibility = 'publik' and version > 0 and (version = 1 or revision_reason is not null)");
        $this->replaceCheck('org_reports_status_check', "status in ('draf', 'terbit')
            and (status = 'terbit') = (snapshot is not null and published_at is not null and published_by is not null
                and num_nulls(income, subsidy, expense, balance, period_start, period_end) = 0)");
        DB::statement('alter table org_reports alter column visibility type varchar(8)');
        DB::statement('alter table org_reports alter column event_id set not null');
        Schema::table('org_reports', fn (Blueprint $table) => $table->dropColumn('narrative'));
    }

    private function replaceCheck(string $name, string $expression): void
    {
        DB::statement("alter table org_reports drop constraint {$name}");
        DB::statement("alter table org_reports add constraint {$name} check ({$expression})");
    }
};
