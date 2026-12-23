<?php

namespace App\Modules\Governance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Governance\Actions\PositionService;
use App\Modules\Governance\Models\Position;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class PositionController extends Controller
{
    public function __construct(private readonly PositionService $positions) {}

    public function index(Organization $organization): JsonResponse
    {
        abort_unless(Gate::any(['create', 'manageSupervisory'], [Position::class, $organization]), 403);

        return response()->json(['data' => Position::query()->where('organization_id', $organization->id)
            ->orderBy('sort_order')->orderBy('id')->get()->map(GovernanceResource::position(...))]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        $supervisory = OrgUnit::query()->where('organization_id', $organization->id)
            ->where('function', 'pengawas')->whereKey((int) $request->input('org_unit_id'))->exists();
        Gate::authorize($supervisory ? 'manageSupervisory' : 'create', [Position::class, $organization]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'level' => ['required', 'in:inti,divisi'],
            'org_unit_id' => ['nullable', 'integer'],
            'role_id' => ['nullable', 'integer'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ]);

        $position = $this->positions->create($organization, $data, $request->user());

        return response()->json(['data' => GovernanceResource::position($position)], 201);
    }

    public function destroy(Request $request, Position $position): Response
    {
        Gate::authorize('update', $position);
        $this->positions->delete($position, $request->user());

        return response()->noContent();
    }

    public function update(Request $request, Position $position): JsonResponse
    {
        Gate::authorize('update', $position);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'role_id' => ['sometimes', 'nullable', 'integer'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'status' => ['sometimes', 'in:aktif,nonaktif'],
        ]);
        if (isset($data['role_id'])) {
            $data['role_id'] = (int) $data['role_id'];
        }

        return response()->json(['data' => GovernanceResource::position($this->positions->update($position, $data, $request->user()))]);
    }
}
