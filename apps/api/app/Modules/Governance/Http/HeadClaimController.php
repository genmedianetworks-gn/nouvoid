<?php

namespace App\Modules\Governance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Governance\Actions\HeadClaims;
use App\Modules\Governance\Models\ChapterHeadClaim;
use App\Modules\Governance\Policies\HeadClaimPolicy;
use App\Modules\Organization\Models\Organization;
use App\Support\PrivateFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class HeadClaimController extends Controller
{
    public function __construct(private readonly HeadClaims $claims, private readonly HeadClaimPolicy $policy) {}

    /** Klaim saya dan antrean sesuai kewenangan. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['status' => ['sometimes', 'string'], 'organization_id' => ['sometimes', 'integer']]);
        $claims = $this->policy->restrict(ChapterHeadClaim::query(), $request->user())
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['organization_id'] ?? null, fn ($q, $id) => $q->where('organization_id', $id))
            ->with(['organization', 'memberProfile'])->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $claims->map(fn (ChapterHeadClaim $claim) => $this->shape($request, $claim))]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        $data = $request->validate([
            'mandate_basis' => ['required', 'string', 'max:2000'],
            'term_name' => ['required', 'string', 'max:100'],
            'term_starts_on' => ['required', 'date_format:Y-m-d'],
            'term_ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:term_starts_on'],
            'evidence' => ['sometimes', 'file', 'max:'.PrivateFiles::MAX_KB],
        ]);

        $claim = $this->claims->submit($request->user(), $organization, $data, $request->file('evidence'));

        return response()->json(['data' => $this->shape($request, $claim)], 201);
    }

    public function screen(Request $request, ChapterHeadClaim $claim): JsonResponse
    {
        abort_unless(Gate::allows('view', $claim), 404);
        Gate::authorize('screen', $claim);
        [$approve, $reason] = $this->decision($request);

        return response()->json(['data' => $this->shape($request, $this->claims->screen($request->user(), $claim, $approve, $reason))]);
    }

    public function moderate(Request $request, ChapterHeadClaim $claim): JsonResponse
    {
        abort_unless(Gate::allows('view', $claim), 404);
        Gate::authorize('moderate', $claim);
        [$approve, $reason] = $this->decision($request);

        return response()->json(['data' => $this->shape($request, $this->claims->moderate($request->user(), $claim, $approve, $reason))]);
    }

    public function cancel(Request $request, ChapterHeadClaim $claim): JsonResponse
    {
        return response()->json(['data' => $this->shape($request, $this->claims->cancel($request->user(), $claim))]);
    }

    public function evidence(ChapterHeadClaim $claim): JsonResponse
    {
        abort_unless(Gate::allows('view', $claim) && $claim->evidence_path !== null, 404);

        return response()->json(['data' => PrivateFiles::temporaryUrl($claim->evidence_disk, $claim->evidence_path)]);
    }

    /** @return array{bool, ?string} */
    private function decision(Request $request): array
    {
        $data = $request->validate(['decision' => ['required', 'in:setuju,tolak'], 'reason' => ['nullable', 'string', 'max:2000']]);

        return [$data['decision'] === 'setuju', $data['reason'] ?? null];
    }

    private function shape(Request $request, ChapterHeadClaim $claim): array
    {
        $claim->loadMissing(['organization', 'memberProfile']);
        $user = $request->user();

        return [
            'id' => $claim->id, 'status' => $claim->status,
            'organization' => GovernanceResource::organization($claim->organization),
            'member_name' => $claim->memberProfile->full_name, 'mandate_basis' => $claim->mandate_basis,
            'term_name' => $claim->term_name, 'term_starts_on' => $claim->term_starts_on->toDateString(),
            'term_ends_on' => $claim->term_ends_on->toDateString(), 'rejection_reason' => $claim->rejection_reason,
            'has_evidence' => $claim->evidence_path !== null,
            'can_screen' => $claim->status === 'screening' && $user->can('screen', $claim),
            'can_moderate' => $claim->status === 'moderasi' && $user->can('moderate', $claim),
            'can_cancel' => in_array($claim->status, ChapterHeadClaim::OPEN, true) && $claim->applicant_user_id === $user->id,
        ];
    }
}
