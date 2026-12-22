<?php

namespace App\Modules\Moderation\Http;

use App\Http\Controllers\Controller;
use App\Modules\Membership\Http\RespondsWithPages;
use App\Modules\Moderation\Actions\Moderate;
use App\Modules\Moderation\Actions\SubmitReport;
use App\Modules\Moderation\Models\ContentReport;
use App\Modules\Moderation\Models\ContentViolation;
use App\Modules\Moderation\ModerationAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    use RespondsWithPages;

    public function __construct(private readonly ModerationAccess $access) {}

    public function store(Request $request, SubmitReport $submit): JsonResponse
    {
        $data = $request->validate([
            'target_type' => ['required', Rule::in(['thread', 'post', 'listing', 'user', 'partner', 'ulasan'])],
            'target_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', Rule::in(ContentReport::REASONS)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->shape($submit->handle($request->user(), $data))], 201);
    }

    public function mine(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);

        return $this->page(ContentReport::query()->where('reporter_user_id', $request->user()->id)->orderByDesc('id')->paginate(20),
            fn (ContentReport $r) => $this->shape($r));
    }

    public function queue(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['baru', 'ditinjau', 'ditindak', 'ditolak'])],
            'organization_id' => ['sometimes', 'integer', 'min:1'],
            'queue' => ['sometimes', Rule::in(['mine', 'all'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $page = $this->access->reports($request->user(), $filters['queue'] ?? 'mine')
            ->when($filters['status'] ?? null,
                fn ($q, $status) => $q->where('status', $status),
                fn ($q) => $q->whereIn('status', ContentReport::OPEN))
            ->when($filters['organization_id'] ?? null, fn ($q, $id) => $q->where('organization_id', $id))
            ->orderBy('id')->paginate(20);

        return $this->page($page, fn (ContentReport $r) => $this->forModerator($r));
    }

    public function show(Request $request, int $report): JsonResponse
    {
        return response()->json(['data' => $this->forModerator($this->find($request, $report))]);
    }

    public function review(Request $request, int $report): JsonResponse
    {
        $found = $this->find($request, $report);
        ContentReport::query()->whereKey($found->id)->where('status', 'baru')
            ->update(['status' => 'ditinjau', 'handler_user_id' => $request->user()->id, 'updated_at' => now()]);

        return response()->json(['data' => $this->forModerator($found->refresh())]);
    }

    public function resolve(Request $request, int $report, Moderate $moderate): JsonResponse
    {
        $found = $this->find($request, $report);
        $data = $request->validate([
            'action' => ['required', Rule::in(['sembunyikan', 'kunci', 'tindak', 'tolak'])],
            'note' => ['nullable', 'string', 'max:500'],
            'violation_category' => ['nullable', Rule::in(ContentViolation::CATEGORIES)],
        ]);
        $resolved = $moderate->resolve($request->user(), $found, $data['action'], $data['note'] ?? null, $data['violation_category'] ?? null);

        return response()->json(['data' => $this->forModerator($resolved)]);
    }

    /** Laporan di luar jangkauan dijawab 404. */
    private function find(Request $request, int $report): ContentReport
    {
        return $this->access->reports($request->user(), 'all')->findOrFail($report);
    }

    /** Untuk pelapor: tanpa siapa yang menangani. */
    private function shape(ContentReport $report): array
    {
        return [
            'id' => $report->id, 'target_type' => $report->target_type, 'target_id' => $report->target_id,
            'reason' => $report->reason, 'note' => $report->note, 'status' => $report->status,
            'created_at' => $report->created_at->toIso8601String(), 'handled_at' => $report->handled_at?->toIso8601String(),
        ];
    }

    private function forModerator(ContentReport $report): array
    {
        $violation = ContentViolation::query()->where('target_type', $report->target_type)
            ->where('target_id', $report->target_id)->whereNull('revoked_at')->first();

        return $this->shape($report) + [
            'organization_id' => $report->organization_id, 'snapshot' => $report->target_snapshot,
            'resolution' => $report->resolution, 'resolution_note' => $report->resolution_note,
            'violation' => $violation ? ['id' => $violation->id, 'category' => $violation->category] : null,
        ];
    }
}
