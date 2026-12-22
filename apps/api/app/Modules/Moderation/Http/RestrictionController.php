<?php

namespace App\Modules\Moderation\Http;

use App\Http\Controllers\Controller;
use App\Modules\Community\ForumAccess;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Moderation\Actions\Moderate;
use App\Modules\Moderation\Models\ContentViolation;
use App\Modules\Moderation\Models\PostingRestriction;
use App\Modules\Moderation\ModerationAccess;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Pencabutan pelanggaran dan larangan posting. */
class RestrictionController extends Controller
{
    public function __construct(private readonly ModerationAccess $access) {}

    public function revokeViolation(Request $request, ContentViolation $violation, Moderate $moderate, ForumAccess $forum): JsonResponse
    {
        $target = $moderate->target($violation->target_type, $violation->target_id);
        $organization = $target instanceof MemberProfile ? $forum->chapterOf($target) : $target->organizationId();
        abort_unless($this->access->isNational($request->user())
            || ($organization !== null && $forum->canModerate($request->user(), $organization)), 403);
        abort_if(MemberProfile::query()->whereKey($violation->member_profile_id)->where('user_id', $request->user()->id)->exists(), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $violation = $moderate->revoke($request->user(), $violation, $data['reason']);

        return response()->json(['data' => ['id' => $violation->id, 'revoked_at' => $violation->revoked_at->toIso8601String()]]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($this->access->isNational($request->user()), 403);
        $data = $request->validate([
            'member_id' => ['required', 'integer', 'min:1'],
            'days' => ['required', 'integer', 'between:1,365'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $member = MemberProfile::query()->findOrFail($data['member_id']);
        if ($member->user_id === $request->user()->id) {
            throw new DomainError('self_moderation', 'Anda tidak bisa membatasi diri sendiri.', 403);
        }

        $restriction = DB::transaction(function () use ($request, $member, $data) {
            $restriction = PostingRestriction::query()->create([
                'user_id' => $member->user_id, 'until' => now()->addDays($data['days']),
                'reason' => $data['reason'], 'created_by' => $request->user()->id,
            ]);
            AuditLog::record($request->user(), 'posting.restricted', $restriction);

            return $restriction;
        });

        return response()->json(['data' => ['id' => $restriction->id, 'until' => $restriction->until->toIso8601String()]], 201);
    }

    public function lift(Request $request, PostingRestriction $restriction): JsonResponse
    {
        abort_unless($this->access->isNational($request->user()), 403);

        DB::transaction(function () use ($request, $restriction) {
            $restriction = PostingRestriction::query()->lockForUpdate()->findOrFail($restriction->id);
            if ($restriction->lifted_at === null) {
                $before = $restriction->attributesToArray();
                $restriction->update(['lifted_at' => now(), 'lifted_by' => $request->user()->id]);
                AuditLog::record($request->user(), 'posting.lifted', $restriction, null, $before);
            }
        });

        return response()->json(['data' => ['id' => $restriction->id]]);
    }
}
