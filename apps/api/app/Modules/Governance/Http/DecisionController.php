<?php

namespace App\Modules\Governance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Governance\Actions\Appeals;
use App\Modules\Governance\Actions\Decisions;
use App\Modules\Governance\AppealAccess;
use App\Modules\Governance\Models\Appeal;
use App\Modules\Governance\Models\Decision;
use App\Modules\Organization\Models\Organization;
use App\Support\PrivateFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class DecisionController extends Controller
{
    public function __construct(private readonly AppealAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $decisions = $this->access->restrict(Decision::query(), $request->user())
            ->with(['organization', 'appeal'])->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $decisions->map(fn (Decision $d) => $this->decision($request, $d))]);
    }

    public function show(Request $request, Decision $decision): JsonResponse
    {
        abort_unless(Gate::allows('view', $decision), 404);

        return response()->json(['data' => $this->decision($request, $decision)]);
    }

    public function store(Request $request, Organization $organization, Decisions $decisions): JsonResponse
    {
        Gate::authorize('record', [Decision::class, $organization]);
        $data = $request->validate([
            'type' => ['required', 'in:penangguhan,hasil_pemilihan,lainnya'],
            'subject_label' => ['required', 'string', 'max:200'],
            'subject_organization_id' => ['required_without:member_number', 'integer'],
            'member_number' => ['sometimes', 'string', 'max:32'],
            'basis' => ['required', 'string', 'max:4000'],
            'effective_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'evidence' => ['sometimes', 'file', 'max:'.PrivateFiles::MAX_KB],
        ]);

        $decision = $decisions->record($request->user(), $organization, $data, $request->file('evidence'));

        return response()->json(['data' => $this->decision($request, $decision)], 201);
    }

    public function evidence(Decision $decision): JsonResponse
    {
        abort_unless(Gate::allows('view', $decision) && $decision->evidence_path !== null, 404);

        return response()->json(['data' => PrivateFiles::temporaryUrl($decision->evidence_disk, $decision->evidence_path)]);
    }

    public function appeal(Request $request, Decision $decision, Appeals $appeals): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:4000']]);
        $appeal = $appeals->submit($request->user(), $decision, $data['reason']);

        return response()->json(['data' => $this->appealShape($request, $appeal)], 201);
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->appeals($request, Appeal::query()->where('appellant_user_id', $request->user()->id));
    }

    /** Antrean peninjau: hanya banding yang boleh diputus user ini. */
    public function queue(Request $request): JsonResponse
    {
        $user = $request->user();
        $ids = Appeal::query()->where('status', 'diajukan')->with('decision')->get()
            ->filter(fn (Appeal $a) => $this->access->canReview($user, $a->decision)
                && $a->decision->decided_by !== $user->id && $a->appellant_user_id !== $user->id)
            ->pluck('id');

        return $this->appeals($request, Appeal::query()->whereIn('id', $ids));
    }

    public function decide(Request $request, Appeal $appeal, Appeals $appeals): JsonResponse
    {
        $data = $request->validate([
            'result' => ['required', 'in:dikabulkan,ditolak'],
            'note' => ['required', 'string', 'max:4000'],
            'restoration' => ['nullable', 'string', 'max:4000'],
        ]);
        $appeal = $appeals->decide($request->user(), $appeal, $data['result'] === 'dikabulkan', $data['note'], $data['restoration'] ?? null);

        return response()->json(['data' => $this->appealShape($request, $appeal)]);
    }

    private function appeals(Request $request, $query): JsonResponse
    {
        return response()->json(['data' => $query->with('decision.organization')->orderByDesc('id')->limit(100)->get()
            ->map(fn (Appeal $a) => $this->appealShape($request, $a))]);
    }

    private function decision(Request $request, Decision $decision): array
    {
        $decision->loadMissing(['organization', 'appeal']);
        $user = $request->user();

        return [
            'id' => $decision->id, 'type' => $decision->type,
            'organization' => GovernanceResource::organization($decision->organization),
            'subject_label' => $decision->subject_label, 'basis' => $decision->basis,
            'decided_at' => $decision->decided_at->setTimezone('Asia/Jakarta')->toIso8601String(),
            'effective_from' => $decision->effective_from->toDateString(),
            'effective_until' => $decision->effective_until?->toDateString(),
            'has_evidence' => $decision->evidence_path !== null,
            'appeal_deadline_at' => Appeals::deadline($decision)->toIso8601String(),
            'appeal' => $decision->appeal ? ['id' => $decision->appeal->id, 'status' => $decision->appeal->status] : null,
            'can_appeal' => $decision->appeal === null && now()->lessThanOrEqualTo(Appeals::deadline($decision))
                && $this->access->isAffected($user, $decision),
        ];
    }

    private function appealShape(Request $request, Appeal $appeal): array
    {
        $appeal->loadMissing('decision.organization');
        $user = $request->user();

        return [
            'id' => $appeal->id, 'status' => $appeal->status, 'reason' => $appeal->reason,
            'review_note' => $appeal->review_note, 'restoration' => $appeal->restoration,
            'submitted_at' => $appeal->created_at->setTimezone('Asia/Jakarta')->toIso8601String(),
            'decided_at' => $appeal->decided_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
            'decision' => [
                'id' => $appeal->decision->id, 'type' => $appeal->decision->type,
                'subject_label' => $appeal->decision->subject_label, 'basis' => $appeal->decision->basis,
                'organization' => GovernanceResource::organization($appeal->decision->organization),
            ],
            'can_decide' => $appeal->status === 'diajukan' && $this->access->canReview($user, $appeal->decision)
                && $appeal->decision->decided_by !== $user->id && $appeal->appellant_user_id !== $user->id,
        ];
    }
}
