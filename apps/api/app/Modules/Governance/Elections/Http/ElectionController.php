<?php

namespace App\Modules\Governance\Elections\Http;

use App\Http\Controllers\Controller;
use App\Modules\Governance\Elections\Actions\Ballots;
use App\Modules\Governance\Elections\Actions\Candidates;
use App\Modules\Governance\Elections\Actions\Handovers;
use App\Modules\Governance\Elections\Actions\Ratification;
use App\Modules\Governance\Elections\Actions\Results;
use App\Modules\Governance\Elections\Actions\Setup;
use App\Modules\Governance\Elections\ElectionAccess;
use App\Modules\Governance\Elections\Models\Candidate;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\Handover;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ElectionController extends Controller
{
    private const DATE = ['date', 'after:2000-01-01', 'before:2100-01-01'];

    public function __construct(private readonly ElectionAccess $access, private readonly ElectionResource $resource) {}

    public function index(Request $request): JsonResponse
    {
        return $this->list($request, Election::query());
    }

    public function organizationIndex(Request $request, Organization $organization): JsonResponse
    {
        return $this->list($request, Election::query()->where('organization_id', $organization->id), [
            'can_create' => $this->access->canOrganize($request->user(), $organization)
                && ! Election::query()->where('organization_id', $organization->id)->where('status', '!=', 'disahkan')->exists(),
        ]);
    }

    public function store(Request $request, Organization $organization, Setup $setup): JsonResponse
    {
        // Tingkat diperiksa lebih dulu: chapter memang tidak punya pemilihan di aplikasi.
        Setup::requireElectable($organization);
        $data = $request->validate($this->schedule('required') + [
            'target_term_id' => ['sometimes', 'integer'],
            'target_term' => ['required_without:target_term_id', 'array'],
            'target_term.name' => ['required_with:target_term', 'string', 'max:100'],
            'target_term.starts_on' => ['required_with:target_term', 'date_format:Y-m-d'],
            'target_term.ends_on' => ['required_with:target_term', 'date_format:Y-m-d', 'after_or_equal:target_term.starts_on', 'after:today'],
            'position_ids' => ['sometimes', 'array', 'min:1', 'max:20'],
            'position_ids.*' => ['integer'],
        ]);

        return $this->respond($request, $setup->create($request->user(), $organization, $data), 201);
    }

    public function show(Request $request, Election $election): JsonResponse
    {
        $this->visible($request, $election);

        return $this->respond($request, $election);
    }

    public function update(Request $request, Election $election, Setup $setup): JsonResponse
    {
        $data = $request->validate($this->schedule('sometimes') + [
            'position_ids' => ['sometimes', 'array', 'min:1', 'max:20'], 'position_ids.*' => ['integer'],
        ]);

        return $this->respond($request, $setup->update($request->user(), $election, $data));
    }

    public function destroy(Request $request, Election $election, Setup $setup): JsonResponse
    {
        $setup->delete($request->user(), $election);

        return response()->json(null, 204);
    }

    public function committee(Request $request, Election $election, Setup $setup): JsonResponse
    {
        $data = $request->validate([
            'members' => ['required', 'array', 'min:2', 'max:30'],
            'members.*.member_number' => ['required', 'string', 'max:32'],
            'members.*.role' => ['required', 'in:ketua,sekretaris,bendahara,anggota'],
            'sk_document_id' => ['required', 'integer'],
        ]);

        return $this->respond($request, $setup->formCommittee($request->user(), $election, $data['members'], $data['sk_document_id']));
    }

    public function openRegistration(Request $request, Election $election, Setup $setup): JsonResponse
    {
        return $this->respond($request, $setup->openRegistration($request->user(), $election));
    }

    public function resume(Request $request, Election $election, Setup $setup): JsonResponse
    {
        $data = $request->validate([
            'registration_closes_at' => ['sometimes', ...self::DATE], 'voting_starts_at' => ['sometimes', ...self::DATE],
            'voting_ends_at' => ['sometimes', ...self::DATE],
        ]);

        return $this->respond($request, $setup->resume($request->user(), $election, $data));
    }

    public function candidates(Request $request, Election $election): JsonResponse
    {
        $this->visible($request, $election);

        return response()->json(['data' => Candidate::query()->where('election_id', $election->id)->orderBy('id')->get()
            ->map(fn (Candidate $c) => $this->resource->candidate($c, $request->user()))]);
    }

    public function nominate(Request $request, Election $election, Candidates $candidates): JsonResponse
    {
        $data = $request->validate([
            'member_number' => ['required', 'string', 'max:32'], 'position_id' => ['required', 'integer'],
            'vision' => ['required', 'string', 'max:2000'], 'mission' => ['required', 'string', 'max:4000'],
        ]);
        $candidate = $candidates->nominate($request->user(), $election, $data);

        return response()->json(['data' => $this->resource->candidate($candidate, $request->user())], 201);
    }

    public function consent(Request $request, Candidate $candidate, Candidates $candidates): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:bersedia,menolak']]);
        $candidate = $candidates->consent($request->user(), $candidate, $data['decision'] === 'bersedia');

        return response()->json(['data' => $this->resource->candidate($candidate, $request->user())]);
    }

    public function screen(Request $request, Candidate $candidate, Candidates $candidates): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:lolos,tidak_lolos'], 'reason' => ['nullable', 'string', 'max:2000'],
        ]);
        $candidate = $candidates->screen($request->user(), $candidate, $data['decision'] === 'lolos', $data['reason'] ?? null);

        return response()->json(['data' => $this->resource->candidate($candidate, $request->user())]);
    }

    public function handovers(Request $request, Election $election): JsonResponse
    {
        $this->visible($request, $election);

        return response()->json(['data' => Handover::query()->where('election_id', $election->rootId())->orderBy('id')->get()
            ->map(fn (Handover $h) => $this->resource->handover($h))]);
    }

    public function handover(Request $request, Election $election, Handovers $handovers): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:ke_panitia,ke_pengurus_baru'],
            'handed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Jakarta')->toDateString()],
            'minutes' => ['required', 'string', 'max:8000'],
        ]);

        return response()->json(['data' => $this->resource->handover($handovers->record($request->user(), $election, $data))], 201);
    }

    public function openVoting(Request $request, Election $election, Ballots $ballots): JsonResponse
    {
        return $this->respond($request, $ballots->open($request->user(), $election));
    }

    public function voters(Request $request, Election $election): JsonResponse
    {
        $this->visible($request, $election);

        return response()->json($this->resource->voters($election));
    }

    public function vote(Request $request, Election $election, Ballots $ballots): JsonResponse
    {
        $data = $request->validate(['position_id' => ['required', 'integer'], 'candidate_id' => ['required', 'integer']]);
        $voted = $ballots->cast($request->user(), $election, $data['position_id'], $data['candidate_id']);

        // Balasan tidak mengulang pilihan.
        return response()->json(['data' => ['sudah_memilih' => $voted]], 201);
    }

    public function closeVoting(Request $request, Election $election, Ballots $ballots): JsonResponse
    {
        return $this->respond($request, $ballots->close($request->user(), $election));
    }

    public function results(Request $request, Election $election): JsonResponse
    {
        $this->visible($request, $election);
        $finalized = $election->finalized_at !== null;
        if (! $finalized && ! ($election->status === 'selesai' && $this->access->isCommittee($request->user(), $election))) {
            throw new DomainError('results_sealed', 'Hasil belum dibuka.', 403);
        }

        return response()->json(['data' => $this->resource->results($election, $finalized)]);
    }

    public function consensus(Request $request, Election $election, Results $results): JsonResponse
    {
        $data = $request->validate([
            'position_id' => ['required', 'integer'], 'note' => ['required', 'string', 'max:4000'],
            'candidate_id' => ['required_without:failed', 'integer'], 'failed' => ['sometimes', 'accepted'],
        ]);
        $candidate = isset($data['failed']) ? null : $data['candidate_id'];

        return $this->respond($request, $results->consensus($request->user(), $election, $data['position_id'], $candidate, $data['note']));
    }

    public function followUp(Request $request, Election $election, Results $results): JsonResponse
    {
        $data = $request->validate([
            'position_id' => ['required', 'integer'], 'registration_closes_at' => ['required', ...self::DATE],
            'voting_starts_at' => ['required', ...self::DATE], 'voting_ends_at' => ['required', ...self::DATE],
        ]);

        return $this->respond($request, $results->followUp($request->user(), $election, $data), 201);
    }

    public function finalize(Request $request, Election $election, Results $results): JsonResponse
    {
        $data = $request->validate(['minutes' => ['nullable', 'string', 'max:20000']]);

        return $this->respond($request, $results->finalize($request->user(), $election, $data['minutes'] ?? null));
    }

    public function ratify(Request $request, Election $election, Ratification $ratification): JsonResponse
    {
        return $this->respond($request, $ratification->ratify($request->user(), $election));
    }

    private function schedule(string $presence): array
    {
        return array_fill_keys(
            ['registration_opens_at', 'registration_closes_at', 'voting_starts_at', 'voting_ends_at'], [$presence, ...self::DATE]
        );
    }

    private function visible(Request $request, Election $election): void
    {
        abort_unless($this->access->canView($request->user(), $election), 404);
    }

    private function list(Request $request, Builder $query, array $meta = []): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => $this->access->restrict($query, $user)->orderByDesc('id')->limit(50)->get()
                ->map(fn (Election $e) => $this->resource->election($e, $user)),
            'meta' => (object) $meta,
        ]);
    }

    private function respond(Request $request, Election $election, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->resource->election($election->refresh(), $request->user())], $status);
    }
}
