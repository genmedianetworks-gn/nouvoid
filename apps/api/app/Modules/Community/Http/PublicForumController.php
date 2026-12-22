<?php

namespace App\Modules\Community\Http;

use App\Http\Controllers\Controller;
use App\Modules\Community\Models\Content;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Community\Models\Post;
use App\Modules\Community\Models\Thread;
use App\Modules\Community\PostTree;
use App\Modules\Community\Presenter;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Membership\Http\RespondsWithPages;
use App\Modules\Moderation\Models\ContentReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Baca saja tanpa masuk, hanya kategori publik. Bentuk jawabannya terpisah agar data anggota
 * tidak ikut keluar: penulis hanya nama depan dan inisial.
 */
class PublicForumController extends Controller
{
    use RespondsWithPages;

    public function __construct(private readonly Presenter $presenter) {}

    public function categories(): JsonResponse
    {
        return response()->json(['data' => $this->public()->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (ForumCategory $c) => ['id' => $c->id, 'name' => $c->name])]);
    }

    public function threads(Request $request, int $category): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $this->public()->findOrFail($category);

        $threads = Thread::query()->where('category_id', $category)->whereNull('hidden_at')
            ->whereNotIn('id', $this->reported('thread'))->with('author')
            ->orderByDesc('last_activity_at')->orderByDesc('id')->paginate(20);

        return $this->page($threads, fn (Thread $thread) => $this->summary($thread));
    }

    public function thread(int $thread, PostTree $tree): JsonResponse
    {
        $thread = Thread::query()->whereNull('hidden_at')->whereNotIn('id', $this->reported('thread'))
            ->whereIn('category_id', $this->public()->select('id'))->findOrFail($thread);
        $withheld = $this->reported('post')->pluck('target_id')->all();

        $posts = $tree->build(
            Post::query()->where('thread_id', $thread->id)->whereNull('parent_id')->orderBy('id')->limit(100)->get()->all(),
            fn (Post $post) => $post->isHidden() || in_array($post->id, $withheld, true),
            fn () => false,
            fn (Post $post, bool $masked) => [
                'id' => $post->id, 'parent_id' => $post->parent_id, 'depth' => $post->depth, 'hidden' => $masked,
                'body' => $masked ? null : $post->body,
                'author' => $masked ? null : $this->author($post),
                'reactions' => $masked ? null : $this->presenter->reactions($post, null)['reactions'],
                'created_at' => $post->created_at->toIso8601String(),
            ],
        );

        return response()->json(['data' => $this->summary($thread) + [
            'body' => $thread->body, 'media' => $this->presenter->media($thread),
            'reactions' => $this->presenter->reactions($thread, null)['reactions'], 'posts' => $posts,
        ]]);
    }

    private function public(): Builder
    {
        return ForumCategory::query()->where('visibility', 'publik')->where('status', 'aktif');
    }

    /** Konten yang dilaporkan cukup banyak akun ditahan dari publik sampai diputus. */
    private function reported(string $type): \Illuminate\Database\Query\Builder
    {
        return DB::table('content_reports')->select('target_id')->where('target_type', $type)
            ->whereIn('status', ContentReport::OPEN)->groupBy('target_id')
            ->havingRaw('count(distinct reporter_user_id) >= ?', [RuleSetting::int('forum.public_hide_reports')]);
    }

    private function summary(Thread $thread): array
    {
        return [
            'id' => $thread->id, 'category_id' => $thread->category_id, 'title' => $thread->title,
            'author' => $this->author($thread), 'created_at' => $thread->created_at->toIso8601String(),
        ];
    }

    private function author(Content $content): array
    {
        return ['name' => Presenter::publicName($content->author->full_name)];
    }
}
