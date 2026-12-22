<?php

namespace App\Modules\Membership\Http;

use App\Http\Controllers\Controller;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\OrgMember;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class MemberDirectoryController extends Controller
{
    use RespondsWithPages;

    /** Anggota yang masih tercatat di organisasi itu; tanpa email, telepon, atau data akun. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('viewDirectory', [MemberProfile::class, $organization]);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);

        $page = OrgMember::query()->select('org_members.*')
            ->join('member_profiles as p', 'p.id', '=', 'org_members.member_profile_id')
            ->where('org_members.organization_id', $organization->id)->whereNull('org_members.left_at')
            ->orderBy('p.full_name')->orderBy('p.id')->with('memberProfile')->paginate(50);

        return $this->page($page, fn (OrgMember $membership) => [
            'full_name' => $membership->memberProfile->full_name,
            'member_number' => $membership->memberProfile->member_number,
            'city' => $membership->memberProfile->city,
            'joined_at' => $membership->joined_at->toDateString(),
            'status' => $membership->memberProfile->status->value,
        ]);
    }
}
