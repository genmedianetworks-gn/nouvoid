<?php

namespace App\Modules\Organization\Reports\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Events\Models\OrgReport;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Reports\Actions\OrgReports;
use App\Modules\Organization\Reports\OrgReportBuilder;
use App\Modules\Organization\Reports\ReportAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Laporan per periode. Laporan event punya jalurnya sendiri. */
class OrgReportController extends Controller
{
    private const KINDS = ['keuangan', 'kegiatan', 'kepengurusan'];

    public function __construct(private readonly ReportAccess $access, private readonly OrgReportBuilder $builder) {}

    /** Versi terbaru tiap laporan yang boleh dibaca. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'organization_id' => ['sometimes', 'integer'], 'kind' => ['sometimes', Rule::in(self::KINDS)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = OrgReport::query()->whereNull('event_id')->where('status', 'terbit')
            ->whereRaw("version = (select max(version) from org_reports latest where latest.event_id is null
                and latest.organization_id = org_reports.organization_id and latest.kind = org_reports.kind
                and latest.period_start = org_reports.period_start and latest.period_end = org_reports.period_end
                and latest.status = 'terbit')")
            ->when($filters['organization_id'] ?? null, fn (Builder $q, $id) => $q->where('organization_id', $id))
            ->when($filters['kind'] ?? null, fn (Builder $q, $kind) => $q->where('kind', $kind));
        $page = $this->access->restrict($query, $request->user('sanctum'))->with('organization')
            ->orderByDesc('published_at')->orderByDesc('id')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (OrgReport $report) => $this->head($report)),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function show(Request $request, OrgReport $orgReport): JsonResponse
    {
        $user = $request->user('sanctum');
        $this->visible($user, $orgReport);

        return response()->json(['data' => $this->content($orgReport, $user)]);
    }

    public function versions(Request $request, OrgReport $orgReport): JsonResponse
    {
        $user = $request->user('sanctum');
        $this->visible($user, $orgReport);
        $drafts = $this->access->canCompose($user, $orgReport->organization, $orgReport->kind);

        return response()->json(['data' => OrgReport::query()->whereNull('event_id')
            ->where('organization_id', $orgReport->organization_id)->where('kind', $orgReport->kind)
            ->where('period_start', $orgReport->period_start->toDateString())->where('period_end', $orgReport->period_end->toDateString())
            ->when(! $drafts, fn (Builder $q) => $q->where('status', 'terbit'))
            ->with('organization')->orderByDesc('version')->get()->map(fn (OrgReport $report) => $this->head($report))]);
    }

    public function draft(Request $request, Organization $organization, OrgReports $reports): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(self::KINDS)],
            'period_start' => ['required', 'date_format:Y-m-d'],
            'period_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_start', 'before_or_equal:'.EffectivePermissions::today()],
            'narrative' => ['nullable', 'string', 'max:10000'],
            'revision_reason' => ['nullable', 'string', 'max:500'],
        ]);
        abort_unless($this->access->canCompose($request->user(), $organization, $data['kind']), 403);
        $report = $reports->draft($request->user(), $organization, $data);

        return response()->json(['data' => $this->content($report, $request->user())], $report->wasRecentlyCreated ? 201 : 200);
    }

    public function update(Request $request, OrgReport $orgReport, OrgReports $reports): JsonResponse
    {
        $this->compose($request, $orgReport);
        $data = $request->validate(['narrative' => ['present', 'nullable', 'string', 'max:10000']]);
        $report = $reports->narrate($request->user(), $orgReport, $data['narrative']);

        return response()->json(['data' => $this->content($report, $request->user())]);
    }

    public function publish(Request $request, OrgReport $orgReport, OrgReports $reports): JsonResponse
    {
        $this->compose($request, $orgReport);

        return response()->json(['data' => $this->content($reports->publish($request->user(), $orgReport), $request->user())]);
    }

    private function visible(?User $user, OrgReport $report): void
    {
        abort_if($report->event_id !== null, 404);
        abort_unless($this->access->canView($user, $report), 404);
    }

    private function compose(Request $request, OrgReport $report): void
    {
        $this->visible($request->user(), $report);
        abort_unless($this->access->canCompose($request->user(), $report->organization, $report->kind), 403);
    }

    private function head(OrgReport $report): array
    {
        return [
            'id' => $report->id, 'kind' => $report->kind, 'version' => $report->version, 'status' => $report->status,
            'organization' => ['id' => $report->organization->id, 'name' => $report->organization->name, 'type' => $report->organization->type->value],
            'period_start' => $report->period_start->toDateString(), 'period_end' => $report->period_end->toDateString(),
            'revision_reason' => $report->revision_reason,
            'published_at' => $report->published_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
            'summary' => $report->kind === 'keuangan' && $report->status === 'terbit'
                ? ['income' => $report->income, 'expense' => $report->expense, 'balance' => $report->balance] : null,
        ];
    }

    private function content(OrgReport $report, ?User $user): array
    {
        $organization = $report->organization;
        $draft = $report->status === 'draf';
        // Draf menampilkan hitungan terkini; laporan terbit selalu salinan bekunya.
        $snapshot = $draft
            ? $this->builder->build($organization, $report->kind, $report->period_start->toDateString(), $report->period_end->toDateString())
            : $report->snapshot;
        $lastEntry = $snapshot['last_entry_id'] ?? null;
        unset($snapshot['last_entry_id']);
        $composer = $this->access->canCompose($user, $organization, $report->kind);

        return $this->head($report) + [
            'narrative' => $report->narrative,
            'content' => $snapshot,
            'changed_since_publish' => ! $draft && $lastEntry !== null
                && $this->builder->changedSince($organization, $lastEntry, $report->period_end->toDateString()),
            'can_edit' => $composer && $draft,
            'can_revise' => $composer && ! $draft,
        ];
    }
}
