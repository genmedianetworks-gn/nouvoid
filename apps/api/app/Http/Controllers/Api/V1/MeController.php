<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Http\OrganizationSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $member = $user->memberProfile()->with('activeMembership.organization')->first();
        $organization = $member?->activeMembership?->organization;

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'email_verified' => $user->email_verified_at !== null,
                'providers' => $user->identities()->orderBy('provider')->pluck('provider'),
                'member' => $member ? [
                    'member_number' => $member->member_number,
                    'type' => $member->type->value,
                    'status' => $member->status->value,
                    'organization' => $organization ? OrganizationSummary::forMember($organization) : null,
                ] : null,
            ],
        ]);
    }
}
