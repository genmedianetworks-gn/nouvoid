<?php

namespace App\Modules\Governance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Governance\Actions\BoardService;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Term;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class BoardController extends Controller
{
    public function __construct(private readonly BoardService $board) {}

    /** Pengurus aktif untuk anggota aktif dan pengurus; akun yang hanya mendaftar tidak. Riwayat (?term_id=) hanya untuk pengelola. */
    public function show(Request $request, Organization $organization): JsonResponse
    {
        $manages = $request->user()->can('viewAny', [Term::class, $organization]);
        abort_unless($organization->isPubliclyVisible() || $manages, 404);
        $user = $request->user();
        abort_unless($manages || $user->memberProfile?->status === MemberStatus::Active
            || app(EffectivePermissions::class)->grants($user)->isNotEmpty(), 403);

        $filters = $request->validate(['term_id' => ['sometimes', 'integer', 'min:1']]);
        $today = EffectivePermissions::today();
        $query = BoardAssignment::query()->where('organization_id', $organization->id);

        if (isset($filters['term_id'])) {
            Gate::authorize('viewAny', [Term::class, $organization]);
            $term = Term::query()->where('organization_id', $organization->id)->findOrFail($filters['term_id']);
            $query->where('term_id', $term->id);
        } else {
            $term = Term::query()->where('organization_id', $organization->id)->where('status', 'aktif')
                ->where('starts_on', '<=', $today)->where('ends_on', '>=', $today)->first();
            $query->effectiveOn($today);
        }

        $assignments = $query->with(['position.unit', 'memberProfile'])->get()
            ->sortBy(fn (BoardAssignment $a) => [$a->position->sort_order, $a->id])->values();

        return response()->json(['data' => [
            'organization' => GovernanceResource::organization($organization),
            'term' => $term ? GovernanceResource::term($term) : null,
            'assignments' => $assignments->map(GovernanceResource::assignment(...)),
        ]]);
    }

    public function head(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('appointHead', [BoardAssignment::class, $organization]);
        $data = $request->validate([
            'member_number' => ['required', 'string', 'max:32'],
            'mandate_basis' => ['required', 'string', 'max:2000'],
            'position_name' => ['sometimes', 'string', 'max:100'],
            'term' => ['sometimes', 'array'],
            'term.name' => ['required_with:term', 'string', 'max:100'],
            'term.starts_on' => ['required_with:term', 'date_format:Y-m-d'],
            'term.ends_on' => ['required_with:term', 'date_format:Y-m-d', 'after_or_equal:term.starts_on'],
        ]);

        return $this->created($this->board->appointHead($organization, $data, $request->user()));
    }

    public function assign(Request $request, Term $term): JsonResponse
    {
        Gate::authorize('create', [BoardAssignment::class, $term->organization]);
        $data = $request->validate([
            'position_id' => ['required', 'integer'],
            'member_number' => ['required', 'string', 'max:32'],
            'starts_on' => ['sometimes', 'date_format:Y-m-d'],
            'mandate_basis' => ['sometimes', 'string', 'max:2000'],
        ]);

        return $this->created($this->board->assign($term, $data, $request->user()));
    }

    public function end(Request $request, BoardAssignment $assignment): JsonResponse
    {
        Gate::authorize('end', $assignment);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        $ended = $this->board->end($assignment, $data['reason'] ?? null, $request->user());

        return response()->json(['data' => GovernanceResource::assignment($ended->load(['position.unit', 'memberProfile']))]);
    }

    private function created(BoardAssignment $assignment): JsonResponse
    {
        return response()->json(['data' => GovernanceResource::assignment($assignment->load(['position.unit', 'memberProfile']))], 201);
    }
}
