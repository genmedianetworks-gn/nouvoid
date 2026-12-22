<?php

namespace App\Modules\Moderation\Http;

use App\Http\Controllers\Controller;
use App\Modules\Community\Models\Content;
use App\Modules\Community\Models\Listing;
use App\Modules\Community\Models\Post;
use App\Modules\Community\Models\Thread;
use App\Modules\Moderation\Actions\Moderate;
use App\Modules\Moderation\Models\ContentViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Tindakan langsung pada konten, tanpa lewat antrean. */
class ContentModerationController extends Controller
{
    public function __construct(private readonly Moderate $moderate) {}

    public function lock(Request $request, Thread $thread): JsonResponse
    {
        return $this->respond($this->moderate->lock($request->user(), $thread, true));
    }

    public function unlock(Request $request, Thread $thread): JsonResponse
    {
        return $this->respond($this->moderate->lock($request->user(), $thread, false));
    }

    public function hideThread(Request $request, Thread $thread): JsonResponse
    {
        return $this->hide($request, $thread);
    }

    public function hidePost(Request $request, Post $post): JsonResponse
    {
        return $this->hide($request, $post);
    }

    public function hideListing(Request $request, Listing $listing): JsonResponse
    {
        return $this->hide($request, $listing);
    }

    public function unhideThread(Request $request, Thread $thread): JsonResponse
    {
        return $this->respond($this->moderate->unhide($request->user(), $thread));
    }

    public function unhidePost(Request $request, Post $post): JsonResponse
    {
        return $this->respond($this->moderate->unhide($request->user(), $post));
    }

    public function unhideListing(Request $request, Listing $listing): JsonResponse
    {
        return $this->respond($this->moderate->unhide($request->user(), $listing));
    }

    private function hide(Request $request, Content $content): JsonResponse
    {
        $this->moderate->authorize($request->user(), $content);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'violation_category' => ['nullable', Rule::in(ContentViolation::CATEGORIES)],
        ]);

        return $this->respond($this->moderate->hide($request->user(), $content, $data['reason'], $data['violation_category'] ?? null));
    }

    private function respond(Content $content): JsonResponse
    {
        return response()->json(['data' => [
            'id' => $content->id, 'status' => $content->status, 'hidden' => $content->isHidden(), 'hidden_reason' => $content->hidden_reason,
        ]]);
    }
}
