<?php

namespace App\Modules\Governance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Governance\Actions\TermService;
use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class TermController extends Controller
{
    public function __construct(private readonly TermService $terms) {}

    public function index(Organization $organization): JsonResponse
    {
        Gate::authorize('viewAny', [Term::class, $organization]);

        return response()->json(['data' => Term::query()->where('organization_id', $organization->id)
            ->orderByDesc('starts_on')->orderByDesc('id')->get()->map(GovernanceResource::term(...))]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('create', [Term::class, $organization]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ]);

        $term = $this->terms->create($organization, $data, $request->user());

        return response()->json(['data' => GovernanceResource::term($term)], 201);
    }

    public function update(Request $request, Term $term): JsonResponse
    {
        Gate::authorize('update', $term);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'starts_on' => ['sometimes', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        return response()->json(['data' => GovernanceResource::term($this->terms->update($term, $data, $request->user()))]);
    }

    public function destroy(Request $request, Term $term): Response
    {
        Gate::authorize('update', $term);
        $this->terms->delete($term, $request->user());

        return response()->noContent();
    }

    public function activate(Request $request, Term $term): JsonResponse
    {
        Gate::authorize('transition', $term);

        return response()->json(['data' => GovernanceResource::term($this->terms->activate($term, $request->user()))]);
    }

    public function close(Request $request, Term $term): JsonResponse
    {
        Gate::authorize('transition', $term);

        return response()->json(['data' => GovernanceResource::term($this->terms->close($term, $request->user()))]);
    }
}
