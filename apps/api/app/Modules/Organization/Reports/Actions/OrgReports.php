<?php

namespace App\Modules\Organization\Reports\Actions;

use App\Models\User;
use App\Modules\Events\Models\OrgReport;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Reports\OrgReportBuilder;
use App\Modules\Organization\Reports\ReportAccess;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class OrgReports
{
    public function __construct(
        private readonly OrgReportBuilder $builder,
        private readonly ReportAccess $access,
        private readonly Ledger $ledger,
    ) {}

    /** Draf baru, atau draf yang sudah ada untuk periode itu. Sesudah ada yang terbit, draf adalah revisi. */
    public function draft(User $user, Organization $organization, array $data): OrgReport
    {
        return DB::transaction(function () use ($user, $organization, $data) {
            $this->lock($organization->id);
            $series = fn () => OrgReport::query()->whereNull('event_id')->where('organization_id', $organization->id)
                ->where('kind', $data['kind'])->where('period_start', $data['period_start'])->where('period_end', $data['period_end']);
            $existing = $series()->where('status', 'draf')->first();
            if ($existing !== null) {
                return $existing;
            }
            $version = (int) $series()->max('version') + 1;
            if ($version > 1 && blank($data['revision_reason'] ?? null)) {
                throw new DomainError('revision_reason_required', 'Tulis alasan revisi.');
            }
            $report = OrgReport::query()->create([
                'organization_id' => $organization->id, 'kind' => $data['kind'], 'version' => $version,
                'period_start' => $data['period_start'], 'period_end' => $data['period_end'],
                'visibility' => $this->access->visibilityFor($organization, $data['kind']),
                'narrative' => $data['narrative'] ?? null,
                'revision_reason' => $version > 1 ? $data['revision_reason'] : null, 'composed_by' => $user->id,
            ]);
            AuditLog::record($user, 'report.drafted', $report, $organization->id);

            return $report->refresh();
        });
    }

    public function narrate(User $user, OrgReport $report, ?string $narrative): OrgReport
    {
        return DB::transaction(function () use ($user, $report, $narrative) {
            $report = $this->lockedDraft($report);
            $before = $report->attributesToArray();
            $report->update(['narrative' => $narrative]);
            AuditLog::record($user, 'report.updated', $report, $report->organization_id, $before);

            return $report;
        });
    }

    /** Isi dihitung ulang di sini lalu dibekukan. Terbit langsung, tanpa pemeriksa. */
    public function publish(User $user, OrgReport $report): OrgReport
    {
        return DB::transaction(function () use ($user, $report) {
            $organization = $this->lock($report->organization_id);
            $report = $this->lockedDraft($report);
            if ($report->kind === 'keuangan') {
                // Kas dikunci supaya angka tidak bergerak selagi dibekukan.
                $this->ledger->lock(...FinancialAccount::query()->where('organization_id', $organization->id)->pluck('id')->all());
            }
            $snapshot = $this->builder->build($organization, $report->kind, $report->period_start->toDateString(), $report->period_end->toDateString());
            $before = $report->attributesToArray();
            $report->update(($snapshot['summary'] ?? []) + [
                'snapshot' => $snapshot, 'status' => 'terbit', 'published_by' => $user->id, 'published_at' => now(),
            ]);
            AuditLog::record($user, 'report.published', $report, $organization->id, $before);

            return $report;
        });
    }

    private function lockedDraft(OrgReport $report): OrgReport
    {
        $report = OrgReport::query()->lockForUpdate()->findOrFail($report->id);
        if ($report->status === 'terbit') {
            throw new DomainError('report_published', 'Laporan ini sudah terbit. Buat revisi.', 409);
        }

        return $report;
    }

    /** "no key update" agar tidak berbenturan dengan entri buku kas yang merujuk organisasi ini. */
    private function lock(int $organizationId): Organization
    {
        return Organization::query()->lock('for no key update')->findOrFail($organizationId);
    }
}
