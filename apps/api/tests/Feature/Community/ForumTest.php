<?php

namespace Tests\Feature\Community;

use App\Models\User;
use App\Modules\Membership\Models\MemberProfile;
use Illuminate\Support\Facades\DB;

class ForumTest extends CommunityTestCase
{
    public function test_categories_follow_visibility(): void
    {
        $national = $this->category();
        $open = $this->category($this->chapterA);
        $closed = $this->category($this->chapterA, 'chapter');

        $inside = $this->get_($this->writer($this->chapterA), '/forum/categories')->assertOk();
        $this->assertEqualsCanonicalizing([$national->id, $open->id, $closed->id], array_column($inside->json('data'), 'id'));

        $outsider = $this->writer($this->chapterB);
        $seen = collect($this->get_($outsider, '/forum/categories')->json('data'));
        $this->assertEqualsCanonicalizing([$national->id, $open->id], $seen->pluck('id')->all());
        $this->assertFalse($seen->firstWhere('id', $open->id)['can_post']);
        $this->get_($outsider, "/forum/categories/{$closed->id}/threads")->assertNotFound();
    }

    public function test_other_chapter_members_cannot_write(): void
    {
        $open = $this->category($this->chapterA);
        $closed = $this->category($this->chapterA, 'chapter');
        $inside = $this->writer($this->chapterA);
        $outsider = $this->writer($this->chapterB);
        $thread = $this->thread($inside, $open);
        $data = ['title' => 'Coba', 'body' => 'Coba tulis.'];

        $this->post_($outsider, "/forum/categories/{$open->id}/threads", $data)->assertForbidden()->assertJsonPath('code', 'category_read_only');
        $this->post_($outsider, "/forum/categories/{$closed->id}/threads", $data)->assertNotFound();
        $this->reply($outsider, $thread)->assertForbidden()->assertJsonPath('code', 'category_read_only');
    }

    public function test_accounts_without_membership_are_rejected(): void
    {
        $category = $this->category();
        $account = User::factory()->create();

        $this->get_(null, '/forum/categories')->assertUnauthorized();
        $this->get_($account, '/forum/categories')->assertForbidden()->assertJsonPath('code', 'membership_required');
        $this->post_($account, "/forum/categories/{$category->id}/threads", ['title' => 'A', 'body' => 'B'])->assertForbidden();
    }

    public function test_writing_requires_accepted_rules(): void
    {
        $category = $this->category();
        $member = $this->member()->user;
        $data = ['title' => 'Halo', 'body' => 'Salam kenal.'];

        $this->post_($member, "/forum/categories/{$category->id}/threads", $data)->assertForbidden()->assertJsonPath('code', 'rules_not_accepted');
        $this->get_($member, '/community/rules')->assertOk()->assertJsonPath('data.accepted', false);
        $this->post_($member, '/community/rules/accept', ['version' => '0'])->assertStatus(409);
        $this->post_($member, '/community/rules/accept', ['version' => '1'])->assertOk();
        $this->post_($member, "/forum/categories/{$category->id}/threads", $data)->assertCreated();
    }

    public function test_replies_nest_to_three_levels_in_the_same_thread(): void
    {
        $category = $this->category();
        $author = $this->writer();
        $thread = $this->thread($author, $category);
        $first = $this->reply($author, $thread)->assertCreated()->json('data.id');
        $second = $this->reply($author, $thread, $first)->json('data.id');
        $third = $this->reply($author, $thread, $second)->json('data.id');

        $this->reply($author, $thread, $third)->assertCreated()->assertJsonPath('data.depth', 3)->assertJsonPath('data.parent_id', $second);
        $this->reply($author, $this->thread($author, $category), $first)->assertUnprocessable();
        $this->assertCount(4, $this->get_($author, "/forum/threads/{$thread}")->json('data.posts'));
    }

    public function test_locked_thread_cannot_be_replied(): void
    {
        $category = $this->category($this->chapterA);
        $author = $this->writer();
        $moderator = $this->moderator($this->chapterA);
        $thread = $this->thread($author, $category);

        $this->post_($author, "/forum/threads/{$thread}/lock")->assertForbidden();
        $this->post_($this->moderator($this->chapterB), "/forum/threads/{$thread}/lock")->assertForbidden();
        $this->post_($moderator, "/forum/threads/{$thread}/lock")->assertOk()->assertJsonPath('data.status', 'dikunci');
        $this->reply($author, $thread)->assertStatus(409)->assertJsonPath('code', 'thread_locked');
        $this->call_($author, 'PUT', "/forum/threads/{$thread}/reaction", ['type' => 'suka'])->assertOk();
        $this->post_($moderator, "/forum/threads/{$thread}/unlock")->assertOk();
        $this->reply($author, $thread)->assertCreated();
    }

    public function test_hidden_thread_and_post_are_not_visible(): void
    {
        $category = $this->category($this->chapterA);
        $author = $this->writer();
        $reader = $this->writer($this->chapterB);
        $moderator = $this->moderator($this->chapterA);
        $thread = $this->thread($author, $category);
        $parent = $this->reply($author, $thread, null, 'Induk disembunyikan.')->json('data.id');
        $this->reply($author, $thread, $parent, 'Anak tetap ada.');
        $lonely = $this->reply($author, $thread, null, 'Tanpa anak.')->json('data.id');

        $this->post_($moderator, "/forum/posts/{$parent}/hide", ['reason' => 'Kasar.'])->assertOk();
        $this->post_($moderator, "/forum/posts/{$lonely}/hide", ['reason' => 'Spam.'])->assertOk();
        $posts = $this->get_($reader, "/forum/threads/{$thread}")->assertOk()->json('data.posts');
        $this->assertCount(2, $posts);
        $this->assertTrue($posts[0]['hidden']);
        $this->assertNull($posts[0]['body']);
        $this->assertNull($posts[0]['author']);

        $this->post_($moderator, "/forum/threads/{$thread}/hide", ['reason' => 'Melanggar.'])->assertOk();
        $this->get_($reader, "/forum/threads/{$thread}")->assertNotFound();
        $this->assertSame([], $this->get_($reader, "/forum/categories/{$category->id}/threads")->json('data'));
        $this->get_($author, "/forum/threads/{$thread}")->assertOk()->assertJsonPath('data.hidden_reason', 'Melanggar.');
        $this->post_($moderator, "/forum/threads/{$thread}/unhide")->assertOk()->assertJsonPath('data.status', 'terbit');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'thread.hidden')->count());
    }

    public function test_second_reaction_replaces_instead_of_duplicating(): void
    {
        $category = $this->category();
        $member = $this->writer();
        $thread = $this->thread($this->writer(), $category);
        $path = "/forum/threads/{$thread}/reaction";

        $this->call_($member, 'PUT', $path, ['type' => 'suka'])->assertOk();
        $this->call_($member, 'PUT', $path, ['type' => 'suka'])->assertOk();
        $this->call_($member, 'PUT', $path, ['type' => 'setuju'])->assertOk()
            ->assertJsonPath('data.reactions.setuju', 1)->assertJsonPath('data.reactions.suka', 0)->assertJsonPath('data.my_reaction', 'setuju');
        $this->assertSame(1, DB::table('reactions')->count());
        $this->assertRejectedByDatabase('reactions_thread_id_member_profile_id_unique', fn () => DB::table('reactions')->insert([
            'thread_id' => $thread, 'member_profile_id' => MemberProfile::query()->where('user_id', $member->id)->value('id'), 'type' => 'suka',
        ]));
        $this->call_($member, 'DELETE', $path)->assertOk()->assertJsonPath('data.my_reaction', null);
    }

    public function test_blocked_users_cannot_interact(): void
    {
        $category = $this->category();
        $first = $this->writer();
        $second = $this->writer();
        $third = $this->writer();
        $thread = $this->thread($first, $category);
        $other = $this->thread($third, $category);
        $post = $this->reply($first, $other)->json('data.id');
        $secondId = $second->memberProfile->id;

        $this->call_($first, 'PUT', "/me/blocks/{$secondId}")->assertNoContent();
        foreach ([
            $this->reply($second, $thread),
            $this->reply($second, $other, $post),
            $this->call_($second, 'PUT', "/forum/posts/{$post}/reaction", ['type' => 'suka']),
        ] as $response) {
            $response->assertForbidden()->assertJsonPath('code', 'blocked_interaction');
        }
        // Dua arah: pemblokir juga tidak bisa membalas yang diblokir, dan tidak lagi melihat tulisannya.
        $theirs = $this->thread($second, $category);
        $this->get_($first, "/forum/threads/{$theirs}")->assertNotFound();
        $this->assertNotContains($theirs, array_column($this->get_($first, "/forum/categories/{$category->id}/threads")->json('data'), 'id'));
        $this->reply($second, $other)->assertCreated();
        $seen = collect($this->get_($first, "/forum/threads/{$other}")->json('data.posts'));
        $this->assertSame([true], $seen->where('blocked', true)->pluck('blocked')->values()->all());
        $this->assertNull($seen->firstWhere('blocked', true)['body']);

        $this->call_($first, 'DELETE', "/me/blocks/{$secondId}")->assertNoContent();
        $this->reply($second, $thread)->assertCreated();
    }

    public function test_locked_member_reads_but_does_not_write(): void
    {
        $category = $this->category();
        $member = $this->writer($this->national);
        $member->memberProfile->forceFill(['type' => 'privater', 'status' => 'ditangguhkan', 'status_source' => 'iuran'])->save();

        $this->get_($member, "/forum/categories/{$category->id}/threads")->assertOk();
        $this->post_($member, "/forum/categories/{$category->id}/threads", ['title' => 'A', 'body' => 'B'])
            ->assertForbidden()->assertJsonPath('code', 'membership_suspended');
    }

    public function test_duplicate_titles_and_blocked_words_are_rejected(): void
    {
        $category = $this->category();
        $this->thread($this->writer(), $category, ['title' => 'Jual cepat']);
        $other = $this->writer();

        $this->post_($other, "/forum/categories/{$category->id}/threads", ['title' => 'JUAL CEPAT', 'body' => 'x'])
            ->assertStatus(409)->assertJsonPath('code', 'duplicate_thread');
        $this->post_($other, "/forum/categories/{$category->id}/threads", ['title' => 'Info', 'body' => 'Main Slot Gacor di sini'])
            ->assertUnprocessable()->assertJsonPath('code', 'content_rejected');
    }

    public function test_repeated_request_returns_the_same_thread(): void
    {
        $category = $this->category();
        $author = $this->writer();
        $data = ['title' => 'Sekali saja', 'body' => 'Isi.'];
        $path = "/forum/categories/{$category->id}/threads";

        $id = $this->post_($author, $path, $data, 'sama')->assertCreated()->json('data.id');
        $this->post_($author, $path, $data, 'sama')->assertOk()->assertJsonPath('data.id', $id);
        $this->post_($author, $path, ['title' => 'Lain', 'body' => 'Isi.'], 'sama')->assertStatus(409);
    }

    public function test_category_management_and_visibility_only_narrows(): void
    {
        $head = $this->officer($this->national, 'ketua_pusat');
        $chapterHead = $this->officer($this->chapterA, 'ketua_chapter');
        $national = "/organizations/{$this->national->id}/forum-categories";
        $chapter = "/organizations/{$this->chapterA->id}/forum-categories";

        $this->post_($chapterHead, $national, ['name' => 'A', 'visibility' => 'publik', 'confirm_public' => true])->assertForbidden();
        $this->post_($this->moderator($this->national, 'moderator_pusat'), $national, ['name' => 'A'])->assertForbidden();
        $this->post_($head, $national, ['name' => 'Publik', 'visibility' => 'publik'])->assertUnprocessable();
        $public = $this->post_($head, $national, ['name' => 'Publik', 'visibility' => 'publik', 'confirm_public' => true])->assertCreated()->json('data.id');
        $members = $this->post_($head, $national, ['name' => 'Anggota'])->assertCreated()->assertJsonPath('data.visibility', 'anggota')->json('data.id');
        $this->post_($chapterHead, $chapter, ['name' => 'X', 'visibility' => 'publik', 'confirm_public' => true])->assertUnprocessable();
        $closed = $this->post_($chapterHead, $chapter, ['name' => 'Tertutup', 'visibility' => 'chapter'])->assertCreated()->json('data.id');

        foreach ([[$head, $members, 'publik'], [$chapterHead, $closed, 'anggota']] as [$user, $id, $visibility]) {
            $this->call_($user, 'PATCH', "/forum-categories/{$id}", ['visibility' => $visibility])
                ->assertUnprocessable()->assertJsonPath('code', 'visibility_cannot_widen');
        }
        $this->call_($head, 'PATCH', "/forum-categories/{$public}", ['visibility' => 'anggota'])->assertOk();
    }

    public function test_database_keeps_public_categories_national(): void
    {
        $this->assertRejectedByDatabase('forum_categories_public_national_check', fn () => $this->category($this->chapterA, 'publik'));
        $this->assertRejectedByDatabase('forum_categories_chapter_only_check', fn () => $this->category($this->national, 'chapter'));
    }

    public function test_public_category_is_readable_without_login_and_masks_authors(): void
    {
        $public = $this->category($this->national, 'publik');
        $members = $this->category();
        $closed = $this->category($this->chapterA, 'chapter');
        $author = $this->writer();
        $author->memberProfile->update(['full_name' => 'Budi Santoso']);
        $thread = $this->thread($author, $public);
        $this->reply($author, $thread);
        $private = $this->thread($author, $members);
        $inside = $this->thread($author, $closed);

        $this->assertSame([$public->id], array_column($this->get_(null, '/public/forum/categories')->assertOk()->json('data'), 'id'));
        $detail = $this->get_(null, "/public/forum/threads/{$thread}")->assertOk()->assertJsonPath('data.author', ['name' => 'Budi S.']);
        $this->assertSame(['name' => 'Budi S.'], $detail->json('data.posts.0.author'));
        foreach ([$private, $inside] as $id) {
            $this->get_(null, "/public/forum/threads/{$id}")->assertNotFound();
        }
        $this->get_(null, "/public/forum/categories/{$members->id}/threads")->assertNotFound();

        // Tiga pelapor berbeda menyembunyikannya dari publik; anggota tetap melihat.
        foreach (range(1, 3) as $ignored) {
            $this->post_($this->writer(), '/reports', ['target_type' => 'thread', 'target_id' => $thread, 'reason' => 'spam'])->assertCreated();
        }
        $this->get_(null, "/public/forum/threads/{$thread}")->assertNotFound();
        $this->get_($author, "/forum/threads/{$thread}")->assertOk();
    }
}
