<?php

namespace App\Modules\Community\Http;

use App\Http\Controllers\Controller;
use App\Modules\Community\Actions\ForumActions;
use App\Modules\Community\ForumAccess;
use App\Modules\Community\Models\Content;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Community\Models\Post;
use App\Modules\Community\Models\Reaction;
use App\Modules\Community\Models\Thread;
use App\Modules\Community\PostTree;
use App\Modules\Community\Presenter;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use App\Modules\Membership\Http\RespondsWithPages;
use App\Modules\Moderation\Blocks;
use App\Modules\Partners\Actions\Placements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ThreadController extends Controller
{
    use ReadsIdempotencyKey, RespondsWithPages;

    public function __construct(
        private readonly ForumAccess $access,
        private readonly ForumActions $actions,
        private readonly Presenter $presenter,
        private readonly Blocks $blocks,
    ) {}

    public function index(Request $request, ForumCategory $forumCategory): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $this->access->requireRead($request->user(), $forumCategory);

        $query = Thread::query()->where('category_id', $forumCategory->id)->whereNull('hidden_at')
            ->with('author', 'media')->withCount(['posts' => fn ($q) => $q->whereNull('hidden_at')])
            ->orderByDesc('last_activity_at')->orderByDesc('id');
        $pinned = app(Placements::class)->live()->where('type', 'pin_thread')->where('forum_category_id', $forumCategory->id)->pluck('thread_id')->all();
        if ($pinned !== []) {
            $query->reorder()->orderByRaw('case when id in ('.implode(',', array_map('intval', $pinned)).') then 0 else 1 end')
                ->orderByDesc('last_activity_at')->orderByDesc('id');
        }

        return $this->page($this->blocks->exclude($query, $request->user()->id)->paginate(20), fn (Thread $thread) => $this->summary($thread) + [
            'replies_count' => $thread->posts_count,
            // Pin berbayar selalu ditandai.
            'pinned' => in_array($thread->id, $pinned, true),
            'paid' => in_array($thread->id, $pinned, true),
            'cover' => $this->presenter->media($thread)[0]['variants']['thumb']['url'] ?? null,
        ]);
    }

    public function store(Request $request, ForumCategory $forumCategory): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:10000'],
            'media_ids' => ['sometimes', 'array', 'max:20'],
            'media_ids.*' => ['integer', 'min:1'],
        ]);
        $thread = $this->actions->createThread($request->user(), $forumCategory, $data, $this->idempotencyKey($request));

        return response()->json(['data' => $this->summary($thread->refresh())], $thread->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, Thread $thread, PostTree $tree): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $user = $request->user();
        $this->access->requireThread($user, $thread);
        abort_if(in_array($thread->author->user_id, $this->blocks->hiddenFrom($user->id), true), 404);

        $viewer = $this->access->findMember($user);
        $moderator = $this->access->canModerate($user, $thread->category->organization);
        $own = $thread->author->user_id === $user->id;
        $open = $thread->status === 'terbit';
        $blockedAuthors = $this->blocks->hiddenFrom($user->id);

        $roots = Post::query()->where('thread_id', $thread->id)->whereNull('parent_id')->orderBy('id')->paginate(20);
        $posts = $tree->build(
            $roots->items(),
            fn (Post $post) => $post->isHidden() && ! $moderator && $post->author->user_id !== $user->id,
            fn (Post $post) => in_array($post->author->user_id, $blockedAuthors, true),
            fn (Post $post, bool $masked, bool $blocked) => [
                'id' => $post->id, 'parent_id' => $post->parent_id, 'depth' => $post->depth,
                'hidden' => $post->isHidden(), 'blocked' => $blocked,
                'body' => $masked || $blocked ? null : $post->body,
                'author' => $masked || $blocked ? null : $this->presenter->author($post->author),
                'hidden_reason' => $post->isHidden() && ! $masked ? $post->hidden_reason : null,
                'created_at' => $post->created_at->toIso8601String(),
                'can' => [
                    'reply' => $open && ! $masked && ! $blocked && ! $post->isHidden(),
                    'report' => ! $masked && $post->author->user_id !== $user->id,
                    'moderate' => $moderator && $post->author->user_id !== $user->id,
                ],
            ] + ($masked || $blocked ? ['reactions' => null, 'my_reaction' => null] : $this->presenter->reactions($post, $viewer)),
        );

        return response()->json(['data' => $this->summary($thread) + [
            'body' => $thread->body,
            'media' => $this->presenter->media($thread),
            'hidden_reason' => $own || $moderator ? $thread->hidden_reason : null,
            'posts' => $posts,
            'can' => [
                'reply' => $open && $viewer !== null && $this->access->canPost($viewer, $thread->category),
                'moderate' => $moderator && ! $own,
                'report' => ! $own,
            ],
        ] + $this->presenter->reactions($thread, $viewer), 'meta' => [
            'current_page' => $roots->currentPage(), 'per_page' => $roots->perPage(), 'total' => $roots->total(), 'last_page' => $roots->lastPage(),
        ]]);
    }

    public function reply(Request $request, Thread $thread): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'parent_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $post = $this->actions->createPost($request->user(), $thread, $data, $this->idempotencyKey($request));

        return response()->json(['data' => [
            'id' => $post->id, 'parent_id' => $post->parent_id, 'depth' => $post->depth, 'body' => $post->body,
        ]], $post->wasRecentlyCreated ? 201 : 200);
    }

    public function reactThread(Request $request, Thread $thread): JsonResponse
    {
        return $this->react($request, $thread);
    }

    public function reactPost(Request $request, Post $post): JsonResponse
    {
        return $this->react($request, $post);
    }

    private function react(Request $request, Content $target): JsonResponse
    {
        $type = $request->isMethod('delete') ? null
            : $request->validate(['type' => ['required', Rule::in(Reaction::TYPES)]])['type'];
        $member = $this->actions->react($request->user(), $target, $type);

        return response()->json(['data' => $this->presenter->reactions($target, $member)]);
    }

    private function summary(Thread $thread): array
    {
        return [
            'id' => $thread->id, 'category_id' => $thread->category_id, 'title' => $thread->title, 'status' => $thread->status,
            'author' => $this->presenter->author($thread->author),
            'created_at' => $thread->created_at->toIso8601String(), 'last_activity_at' => $thread->last_activity_at->toIso8601String(),
        ];
    }
}
