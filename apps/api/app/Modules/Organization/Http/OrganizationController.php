<?php

namespace App\Modules\Organization\Http;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrganizationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['sometimes', Rule::enum(OrganizationType::class)],
            'parent_id' => ['sometimes', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Organization::query()->publiclyVisible()->with('parent')
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($filters['parent_id'] ?? null, fn ($q, $id) => $q->where('parent_id', $id))
            ->orderBy('name')->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json([
            'data' => collect($page->items())->map(OrganizationSummary::forPublic(...)),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function show(int $organization): JsonResponse
    {
        $model = Organization::query()->publiclyVisible()->with('parent')->findOrFail($organization);

        return response()->json(['data' => OrganizationSummary::forPublic($model)]);
    }
}
