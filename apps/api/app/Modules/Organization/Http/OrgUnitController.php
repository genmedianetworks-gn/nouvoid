<?php

namespace App\Modules\Organization\Http;

use App\Http\Controllers\Controller;
use App\Modules\Governance\Http\GovernanceResource;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\Position;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class OrgUnitController extends Controller
{
    private const FUNCTIONS = 'in:mitra,keuangan,acara,lainnya,pengawas';

    public function index(Organization $organization): JsonResponse
    {
        abort_unless(Gate::any(['create', 'manageSupervisory'], [OrgUnit::class, $organization]), 403);

        return response()->json(['data' => OrgUnit::query()->where('organization_id', $organization->id)
            ->orderBy('name')->get()->map(GovernanceResource::unit(...))]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize($request->input('function') === 'pengawas' ? 'manageSupervisory' : 'create', [OrgUnit::class, $organization]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'function' => ['required', self::FUNCTIONS],
        ]);

        $unit = DB::transaction(function () use ($request, $organization, $data) {
            $unit = OrgUnit::query()->create($data + ['organization_id' => $organization->id, 'status' => 'aktif']);
            AuditLog::record($request->user(), 'unit.created', $unit, $organization->id);

            return $unit;
        });

        return response()->json(['data' => GovernanceResource::unit($unit)], 201);
    }

    public function destroy(Request $request, OrgUnit $unit): Response
    {
        Gate::authorize('update', $unit);
        DB::transaction(function () use ($request, $unit) {
            if (Position::query()->where('org_unit_id', $unit->id)->exists()) {
                throw new DomainError('unit_in_use', 'Unit yang sudah punya jabatan hanya bisa dinonaktifkan.', 409);
            }
            AuditLog::record($request->user(), 'unit.deleted', $unit, $unit->organization_id, $unit->attributesToArray());
            $unit->delete();
        });

        return response()->noContent();
    }

    public function update(Request $request, OrgUnit $unit): JsonResponse
    {
        Gate::authorize('update', $unit);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'function' => ['sometimes', self::FUNCTIONS],
            'status' => ['sometimes', 'in:aktif,nonaktif'],
        ]);

        if (($data['function'] ?? null) === 'pengawas' && $unit->function !== 'pengawas') {
            Gate::authorize('manageSupervisory', [OrgUnit::class, $unit->organization]);
        }

        DB::transaction(function () use ($request, $unit, $data) {
            // Fungsi menentukan izin jabatan di dalamnya, jadi terkunci setelah ada jabatan.
            if (isset($data['function']) && $data['function'] !== $unit->function
                && Position::query()->where('org_unit_id', $unit->id)->exists()) {
                throw new DomainError('unit_in_use', 'Fungsi unit yang sudah punya jabatan tidak bisa diubah.', 409);
            }
            $before = $unit->attributesToArray();
            $unit->update($data);
            AuditLog::record($request->user(), 'unit.updated', $unit, $unit->organization_id, $before);
        });

        return response()->json(['data' => GovernanceResource::unit($unit)]);
    }
}
