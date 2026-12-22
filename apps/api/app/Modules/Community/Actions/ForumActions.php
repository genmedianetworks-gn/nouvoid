<?php

namespace App\Modules\Community\Actions;

use App\Models\User;
use App\Modules\Community\ForumAccess;
use App\Modules\Community\Models\Content;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Community\Models\Post;
use App\Modules\Community\Models\Reaction;
use App\Modules\Community\Models\Thread;
use App\Modules\Content\MediaStorage;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Moderation\Blocks;
use App\Modules\Moderation\ContentFilter;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class ForumActions
{
    public function __construct(
        private readonly ForumAccess $access,
        private readonly Blocks $blocks,
        private readonly ContentFilter $filter,
        private readonly MediaStorage $media,
    ) {}

    public function createThread(User $user, ForumCategory $category, array $data, string $key): Thread
    {
        $this->access->requireRead($user, $category);
        $member = $this->access->writer($user);
        $this->requirePost($member, $category);

        return DB::transaction(function () use ($user, $member, $category, $data, $key) {
            // Kategori dikunci: judul ganda dan kirim ulang diperiksa bergiliran.
            ForumCategory::query()->lockForUpdate()->findOrFail($category->id);

            $previous = Thread::query()->where('author_member_id', $member->id)->where('idempotency_key', $key)->first();
            if ($previous !== null) {
                return $this->replay($previous, $previous->category_id === $category->id && $previous->title === $data['title'] && $previous->body === $data['body']);
            }

            $this->filter->check($data['title'], $data['body']);
            $since = now()->subHours(RuleSetting::int('forum.duplicate_title_hours'));
            if (Thread::query()->where('category_id', $category->id)->whereRaw('lower(title) = lower(?)', [$data['title']])->where('created_at', '>', $since)->exists()) {
                throw new DomainError('duplicate_thread', 'Judul yang sama baru saja diposting di kategori ini.', 409);
            }

            $thread = Thread::query()->create([
                'category_id' => $category->id, 'author_member_id' => $member->id, 'title' => $data['title'],
                'body' => $data['body'], 'last_activity_at' => now(), 'idempotency_key' => $key,
            ]);
            $this->media->attach($user, $thread, $data['media_ids'] ?? [], 5);

            return $thread;
        });
    }

    public function createPost(User $user, Thread $thread, array $data, string $key): Post
    {
        $this->access->requireThread($user, $thread);
        $member = $this->access->writer($user);
        $this->requirePost($member, $thread->category);

        return DB::transaction(function () use ($user, $member, $thread, $data, $key) {
            // Baris thread dikunci agar balasan tidak menyelip saat thread sedang dikunci moderator.
            $thread = Thread::query()->lockForUpdate()->findOrFail($thread->id);

            $previous = Post::query()->where('author_member_id', $member->id)->where('idempotency_key', $key)->first();
            if ($previous !== null) {
                return $this->replay($previous, $previous->thread_id === $thread->id && $previous->body === $data['body']);
            }

            if ($thread->isHidden()) {
                throw new DomainError('content_hidden', 'Thread ini disembunyikan.', 409);
            }
            if ($thread->status === 'dikunci') {
                throw new DomainError('thread_locked', 'Thread ini dikunci.', 409);
            }
            $this->blocks->requireInteraction($user->id, $thread->author->user_id);

            $parent = null;
            if (($data['parent_id'] ?? null) !== null) {
                $parent = Post::query()->where('thread_id', $thread->id)->find($data['parent_id'])
                    ?? throw new DomainError('invalid_parent', 'Balasan induk tidak ada di thread ini.');
                if ($parent->isHidden()) {
                    throw new DomainError('content_hidden', 'Balasan itu disembunyikan.', 409);
                }
                $this->blocks->requireInteraction($user->id, $parent->author->user_id);
                // Lebih dalam dari batas ditempel sebagai saudara balasan yang dituju.
                if ($parent->depth >= RuleSetting::int('forum.max_reply_depth')) {
                    $parent = Post::query()->findOrFail($parent->parent_id);
                }
            }
            $this->filter->check($data['body']);

            $post = Post::query()->create([
                'thread_id' => $thread->id, 'parent_id' => $parent?->id, 'depth' => $parent ? $parent->depth + 1 : 1,
                'author_member_id' => $member->id, 'body' => $data['body'], 'idempotency_key' => $key,
            ]);
            $thread->update(['last_activity_at' => now()]);

            return $post;
        });
    }

    /** Satu reaksi per anggota per target: yang baru mengganti, null menghapus. */
    public function react(User $user, Content $target, ?string $type): MemberProfile
    {
        $thread = $target instanceof Thread ? $target : $target->thread;
        $this->access->requireThread($user, $thread);
        $member = $this->access->writer($user);

        if ($thread->isHidden() || $target->isHidden()) {
            throw new DomainError('content_hidden', 'Konten ini disembunyikan.', 409);
        }
        $column = $target instanceof Thread ? 'thread_id' : 'post_id';

        if ($type === null) {
            Reaction::query()->where($column, $target->id)->where('member_profile_id', $member->id)->delete();

            return $member;
        }

        $this->blocks->requireInteraction($user->id, $target->author->user_id);
        Reaction::query()->upsert(
            [[$column => $target->id, 'member_profile_id' => $member->id, 'type' => $type]],
            [$column, 'member_profile_id'],
            ['type', 'updated_at'],
        );

        return $member;
    }

    private function requirePost(MemberProfile $member, ForumCategory $category): void
    {
        if (! $this->access->canPost($member, $category)) {
            throw new DomainError('category_read_only', 'Anda hanya bisa membaca kategori ini.', 403);
        }
    }

    private function replay(Thread|Post $previous, bool $same): Thread|Post
    {
        return $same ? $previous : throw new DomainError('idempotency_conflict', 'Idempotency-Key sudah dipakai untuk kiriman lain.', 409);
    }
}
