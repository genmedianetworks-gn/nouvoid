<?php

namespace App\Modules\Events\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Events\Actions\Reports;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\OrgReport;
use App\Modules\Events\ReportBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EventReportController extends Controller
{
    public function __construct(private readonly EventAccess $access, private readonly ReportBuilder $builder) {}

    /** Versi terbaru tiap event yang sudah terbit. */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['organization_id' => ['sometimes', 'integer'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $page = OrgReport::query()->where('status', 'terbit')->whereNotNull('event_id')
            ->whereRaw("version = (select max(version) from org_reports latest where latest.event_id = org_reports.event_id and latest.status = 'terbit')")
            ->when($request->query('organization_id'), fn ($q, $id) => $q->where('organization_id', $id))
            ->whereHas('event.organization', fn ($q) => $q->publiclyVisible())
            ->with('event.organization')->orderByDesc('published_at')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (OrgReport $report) => $this->head($report) + [
                'title' => $report->event->title, 'organization' => $report->snapshot['event']['organization'],
                'summary' => $report->snapshot['summary'],
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function show(Request $request, OrgReport $orgReport): JsonResponse
    {
        $report = $orgReport;
        // Laporan organisasi punya aturan lihatnya sendiri; tidak boleh lewat jalur event.
        abort_if($report->event_id === null, 404);
        $user = $request->user('sanctum');
        $event = $report->event;
        if ($report->status === 'draf') {
            abort_unless($this->seesDraft($user, $event), 404);
        } else {
            abort_unless($this->access->canView($user, $event), 404);
        }

        return response()->json(['data' => $this->content($report, $user)]);
    }

    public function versions(Request $request, Event $event): JsonResponse
    {
        $user = $request->user('sanctum');
        abort_unless($this->access->canView($user, $event), 404);
        $drafts = $this->seesDraft($user, $event);

        return response()->json(['data' => OrgReport::query()->where('event_id', $event->id)
            ->when(! $drafts, fn ($q) => $q->where('status', 'terbit'))->orderByDesc('version')->get()
            ->map(fn (OrgReport $report) => $this->head($report))]);
    }

    public function draft(Request $request, Event $event, Reports $reports): JsonResponse
    {
        abort_unless($this->access->canView($request->user(), $event), 404);
        abort_unless($this->access->isOrgTreasurer($request->user(), $event), 403);
        $data = $request->validate(['revision_reason' => ['nullable', 'string', 'max:500']]);
        $report = $reports->draft($request->user(), $event, $data['revision_reason'] ?? null);

        return response()->json(['data' => $this->content($report, $request->user())], $report->wasRecentlyCreated ? 201 : 200);
    }

    public function publish(Request $request, OrgReport $orgReport, Reports $reports): JsonResponse
    {
        $report = $orgReport;
        abort_if($report->event_id === null, 404);
        $event = $report->event;
        abort_unless($this->access->canView($request->user(), $event), 404);
        abort_unless($this->access->isOrgTreasurer($request->user(), $event), 403);

        return response()->json(['data' => $this->content($reports->publish($request->user(), $report), $request->user())]);
    }

    private function seesDraft(?User $user, Event $event): bool
    {
        return $this->access->isOrgTreasurer($user, $event) || $this->access->role($user, $event) === 'bendahara';
    }

    private function head(OrgReport $report): array
    {
        return [
            'id' => $report->id, 'event_id' => $report->event_id, 'version' => $report->version, 'status' => $report->status,
            'published_at' => EventResource::time($report->published_at), 'revision_reason' => $report->revision_reason,
            'superseded' => OrgReport::query()->where('event_id', $report->event_id)->where('status', 'terbit')
                ->where('version', '>', $report->version)->exists(),
        ];
    }

    private function content(OrgReport $report, ?User $user): array
    {
        $event = $report->event->fresh();
        $published = $report->status === 'terbit';
        $full = $this->access->canViewFullReport($user, $event);
        // Draf menampilkan angka buku kas saat ini; yang terbit memakai isi yang dibekukan.
        $snapshot = $published ? $report->snapshot : $this->builder->build($event);
        $changed = $published && $this->builder->lastEntryId($event) > $snapshot['last_entry_id'];
        $snapshot = $this->builder->resolve($snapshot, $full);
        if (! $full) {
            $content = $this->builder->publicView($snapshot);
        } else {
            $content = $snapshot;
            unset($content['last_entry_id']);
        }

        // Pemindahan sisa dana terjadi sesudah terbit, jadi ditambahkan saat dibaca.
        if ($published && ($transfers = $this->builder->surplusTransfers($event)) !== []) {
            $content['surplus_transfers'] = $transfers;
        }

        return $this->head($report) + [
            'full' => $full,
            'changed_since_publish' => $changed,
            'can_publish' => ! $published && $this->access->isOrgTreasurer($user, $event),
            'content' => $content,
        ];
    }
}
