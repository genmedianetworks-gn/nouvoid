<?php

namespace App\Modules\Governance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Governance\EffectivePermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MyPermissionsController extends Controller
{
    public function __invoke(Request $request, EffectivePermissions $permissions): JsonResponse
    {
        $data = $permissions->grants($request->user())
            ->filter(fn (array $grant) => $grant['permissions']->isNotEmpty())
            ->map(function (array $grant) {
                $assignment = $grant['assignment'];

                return [
                    'organization' => GovernanceResource::organization($assignment->organization),
                    'unit' => $assignment->position->unit?->name,
                    'position' => $assignment->position->name,
                    'term' => [
                        'id' => $assignment->term->id, 'name' => $assignment->term->name,
                        'ends_on' => $assignment->term->ends_on->toDateString(),
                    ],
                    'permissions' => $grant['permissions']
                        ->map(fn ($row) => ['code' => $row->permission, 'scope' => $row->scope]),
                ];
            })
            ->values();

        return response()->json(['data' => $data]);
    }
}
