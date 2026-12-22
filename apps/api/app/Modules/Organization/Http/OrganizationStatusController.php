<?php

namespace App\Modules\Organization\Http;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Status asli beserta alasannya, hanya untuk pengurus terkait. */
class OrganizationStatusController extends Controller
{
    public function __invoke(Request $request, Organization $organization): JsonResponse
    {
        // Organisasi tersembunyi dijawab 404 agar keberadaannya tidak bocor.
        abort_unless($request->user()->can('viewStatusReason', $organization), $organization->isPubliclyVisible() ? 403 : 404);

        return response()->json(['data' => [
            'status' => $organization->status->value,
            'status_reason' => $organization->status_reason,
        ]]);
    }
}
