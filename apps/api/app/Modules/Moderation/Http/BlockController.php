<?php

namespace App\Modules\Moderation\Http;

use App\Http\Controllers\Controller;
use App\Modules\Membership\Models\MemberProfile;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Blokir adalah pilihan pribadi: tidak menghapus apa pun dan tidak memberi tahu yang diblokir. */
class BlockController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $members = MemberProfile::query()
            ->whereIn('user_id', DB::table('user_blocks')->where('blocker_user_id', $request->user()->id)->select('blocked_user_id'))
            ->orderBy('full_name')->get();

        return response()->json(['data' => $members->map(fn (MemberProfile $m) => ['member_id' => $m->id, 'name' => $m->full_name])]);
    }

    public function store(Request $request, int $member): Response
    {
        $blocked = MemberProfile::query()->findOrFail($member)->user_id;
        if ($blocked === $request->user()->id) {
            throw new DomainError('self_block', 'Anda tidak bisa memblokir diri sendiri.');
        }
        DB::table('user_blocks')->insertOrIgnore(['blocker_user_id' => $request->user()->id, 'blocked_user_id' => $blocked]);

        return response()->noContent();
    }

    public function destroy(Request $request, int $member): Response
    {
        $blocked = MemberProfile::query()->findOrFail($member)->user_id;
        DB::table('user_blocks')->where('blocker_user_id', $request->user()->id)->where('blocked_user_id', $blocked)->delete();

        return response()->noContent();
    }
}
