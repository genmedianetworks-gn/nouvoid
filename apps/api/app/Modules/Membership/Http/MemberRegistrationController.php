<?php

namespace App\Modules\Membership\Http;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Membership\Actions\ApplyMember;
use App\Modules\Membership\Actions\ReviewMember;
use App\Modules\Membership\Models\MemberRegistration;
use App\Modules\Membership\RegistrationAccess;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MemberRegistrationController extends Controller
{
    use ReadsIdempotencyKey, RespondsWithPages;

    public function __construct(private readonly RegistrationResource $resource, private readonly RegistrationAccess $access) {}

    public function store(Request $request, ApplyMember $apply): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['anggota_chapter', 'privater'])],
            'chapter_id' => ['required_if:type,anggota_chapter', 'prohibited_if:type,privater', 'integer', 'min:1'],
            'periods' => ['required_if:type,privater', 'prohibited_if:type,anggota_chapter', 'integer', Rule::in(ApplyMember::MONTHLY_PERIODS)],
            'full_name' => ['required', 'string', 'max:150'],
            'city' => ['required', 'string', 'max:100'],
            'adart_version' => ['required', 'string', 'max:20'],
            'adart_accepted' => ['required', 'accepted'],
        ]);
        $registration = $apply->handle($request->user(), $data, $this->idempotencyKey($request));

        return $this->respond($request, $registration, $registration->wasRecentlyCreated ? 201 : 200);
    }

    public function mine(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $user = $request->user();

        return $this->page(MemberRegistration::query()->where('user_id', $user->id)->orderByDesc('id')->paginate(20),
            fn (MemberRegistration $r) => $this->resource->member($r, $user));
    }

    public function queue(Request $request, Organization $organization, EffectivePermissions $permissions): JsonResponse
    {
        abort_unless($permissions->allows($request->user(), Permission::DecideMemberRegistrations, $organization), 403);
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['diajukan', 'menunggu_bayar', 'disetujui', 'ditolak', 'dibatalkan'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user();

        $page = MemberRegistration::query()->where('organization_id', $organization->id)
            ->when($filters['status'] ?? null,
                fn ($q, $status) => $q->where('status', $status),
                fn ($q) => $q->whereIn('status', MemberRegistration::OPEN))
            ->orderBy('id')->paginate(20);

        return $this->page($page, fn (MemberRegistration $r) => $this->resource->member($r, $user));
    }

    public function show(Request $request, MemberRegistration $memberRegistration): JsonResponse
    {
        $this->requireVisible($request, $memberRegistration);

        return $this->respond($request, $memberRegistration);
    }

    public function approve(Request $request, MemberRegistration $memberRegistration, ReviewMember $review): JsonResponse
    {
        $this->requireDecider($request, $memberRegistration);

        return $this->respond($request, $review->approve($request->user(), $memberRegistration));
    }

    public function reject(Request $request, MemberRegistration $memberRegistration, ReviewMember $review): JsonResponse
    {
        $this->requireDecider($request, $memberRegistration);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->respond($request, $review->reject($request->user(), $memberRegistration, $data['reason']));
    }

    public function cancel(Request $request, MemberRegistration $memberRegistration, ReviewMember $review): JsonResponse
    {
        $this->requireVisible($request, $memberRegistration);
        abort_unless($memberRegistration->user_id === $request->user()->id, 403);

        return $this->respond($request, $review->cancel($request->user(), $memberRegistration));
    }

    private function requireVisible(Request $request, MemberRegistration $registration): void
    {
        abort_unless($this->access->canViewMember($request->user(), $registration), 404);
    }

    private function requireDecider(Request $request, MemberRegistration $registration): void
    {
        $this->requireVisible($request, $registration);
        abort_unless($this->access->canDecideMember($request->user(), $registration) || $registration->user_id === $request->user()->id, 403);
    }

    private function respond(Request $request, MemberRegistration $registration, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->resource->member($registration->refresh(), $request->user())], $status);
    }
}
