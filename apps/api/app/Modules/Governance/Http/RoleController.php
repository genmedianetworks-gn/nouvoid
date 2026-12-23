<?php

namespace App\Modules\Governance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\Role;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Organization\Enums\OrganizationType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    public function index(Request $request, EffectivePermissions $permissions): JsonResponse
    {
        // Admin sistem butuh daftar ini untuk mengisi dewan pengawas.
        abort_unless($permissions->holdsAnywhere($request->user(), Permission::ManagePositions) || SystemAdmin::isActive($request->user()), 403);
        $filters = $request->validate(['organization_type' => ['sometimes', Rule::enum(OrganizationType::class)]]);

        return response()->json(['data' => Role::query()
            ->when($filters['organization_type'] ?? null, fn ($q, $type) => $q->where('organization_type', $type))
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'organization_type', 'is_head', 'unit_function'])]);
    }
}
