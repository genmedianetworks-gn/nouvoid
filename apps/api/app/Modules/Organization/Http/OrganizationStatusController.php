<?php

namespace App\Modules\Organization\Http;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Dues\Models\Due;
use App\Modules\Finance\Dues\Standing;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Status asli beserta alasannya, hanya untuk pengurus terkait. */
class OrganizationStatusController extends Controller
{
    public function __invoke(Request $request, Organization $organization, Standing $standing): JsonResponse
    {
        // Organisasi tersembunyi dijawab 404 agar keberadaannya tidak bocor.
        abort_unless($request->user()->can('viewStatusReason', $organization), $organization->isPubliclyVisible() ? 403 : 404);

        return response()->json(['data' => [
            'status' => $organization->status->value,
            'status_reason' => $organization->status_reason,
            'has_voting_right' => $organization->type === OrganizationType::Chapter ? $standing->hasVotingRight($organization) : null,
            // Tanpa nominal: pemegang izin ini tidak semuanya berhak melihatnya.
            'overdue' => ($model = Standing::dueModel($organization)) === null ? [] : $model::query()
                ->where('organization_id', $organization->id)->where('status', 'menunggak')->orderBy('due_at')->get()
                ->map(fn (Due $due) => ['period' => $due->periodLabel(), 'due_at' => $due->due_at->setTimezone('Asia/Jakarta')->toIso8601String()])
                ->all(),
        ]]);
    }
}
