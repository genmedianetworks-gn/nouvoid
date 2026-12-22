<?php

namespace App\Modules\Membership\Http;

use App\Http\Controllers\Controller;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Http\OrganizationSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ProfileController extends Controller
{
    use ResolvesOwnProfile;

    public function show(Request $request): JsonResponse
    {
        $profile = $this->ownProfile($request);
        Gate::authorize('view', $profile);

        return $this->respond($profile);
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $profile = $this->ownProfile($request);
        Gate::authorize('update', $profile);
        $profile->update($request->validated());

        return $this->respond($profile);
    }

    private function respond(MemberProfile $profile): JsonResponse
    {
        $membership = $profile->activeMembership()->with('organization')->first();

        return response()->json(['data' => [
            'full_name' => $profile->full_name,
            'member_number' => $profile->member_number,
            'city' => $profile->city,
            'joined_at' => $profile->joined_at?->toDateString(),
            'type' => $profile->type->value,
            'status' => $profile->status->value,
            // Hanya privater: masa berlaku yang sudah dibayar.
            'paid_until' => $membership?->paid_until?->toDateString(),
            'membership' => $membership ? [
                'joined_at' => $membership->joined_at->toDateString(),
                'organization' => OrganizationSummary::forMember($membership->organization),
            ] : null,
        ]]);
    }
}
