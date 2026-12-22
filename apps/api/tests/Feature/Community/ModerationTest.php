<?php

namespace Tests\Feature\Community;

use App\Models\User;
use App\Modules\Moderation\Violations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ModerationTest extends CommunityTestCase
{
    private function report(User $user, string $type, int $id, string $reason = 'spam'): int
    {
        return $this->post_($user, '/reports', ['target_type' => $type, 'target_id' => $id, 'reason' => $reason])->assertCreated()->json('data.id');
    }

    private function queue(User $moderator, string $query = ''): array
    {
        return array_column($this->get_($moderator, "/moderation/reports{$query}")->assertOk()->json('data'), 'id');
    }

    public function test_reports_reach_the_right_moderator(): void
    {
        $chapterModerator = $this->moderator($this->chapterA);
        $otherModerator = $this->moderator($this->chapterB);
        $national = $this->moderator($this->national, 'moderator_pusat');
        $author = $this->writer($this->chapterA);
        $reporter = $this->writer($this->chapterB);
        $local = $this->report($reporter, 'thread', $this->thread($author, $this->category($this->chapterA)));
        $central = $this->report($reporter, 'thread', $this->thread($author, $this->category()));
        // Chapter tanpa moderator aktif jatuh ke nasional.
        $orphan = $this->report($reporter, 'listing', $this->listing($this->writer($this->chapterEast)));

        $this->assertSame([$local], $this->queue($chapterModerator));
        $this->assertSame([], $this->queue($otherModerator));
        $this->assertEqualsCanonicalizing([$central, $orphan], $this->queue($national));
        $this->assertEqualsCanonicalizing([$local, $central, $orphan], $this->queue($national, '?queue=all'));
        $this->get_($otherModerator, "/moderation/reports/{$local}")->assertNotFound();
        $this->post_($otherModerator, "/moderation/reports/{$local}/resolve", ['action' => 'tolak'])->assertNotFound();
        $this->get_($reporter, '/moderation/reports')->assertForbidden();
    }

    public function test_moderator_cannot_handle_reports_about_own_content(): void
    {
        $moderator = $this->moderator($this->chapterA);
        $national = $this->moderator($this->national, 'moderator_pusat');
        $thread = $this->thread($moderator, $this->category($this->chapterA));
        $id = $this->report($this->writer($this->chapterB), 'thread', $thread);

        $this->assertSame([], $this->queue($moderator));
        $this->assertSame([$id], $this->queue($national));
        $this->post_($moderator, "/forum/threads/{$thread}/hide", ['reason' => 'x'])->assertForbidden()->assertJsonPath('code', 'self_moderation');
    }

    public function test_resolving_hides_content_closes_all_reports_and_records_violation(): void
    {
        $moderator = $this->moderator($this->chapterA);
        $author = $this->writer();
        $thread = $this->thread($author, $this->category($this->chapterA));
        $first = $this->report($this->writer(), 'thread', $thread);
        $second = $this->report($this->writer(), 'thread', $thread, 'clickbait');

        $this->post_($moderator, "/moderation/reports/{$first}/review")->assertOk()->assertJsonPath('data.status', 'ditinjau');
        $this->post_($moderator, "/moderation/reports/{$first}/resolve", ['action' => 'sembunyikan', 'note' => 'Judul menyesatkan.', 'violation_category' => 'clickbait'])
            ->assertOk()->assertJsonPath('data.status', 'ditindak');

        $this->assertSame('disembunyikan', DB::table('threads')->value('status'));
        $this->assertSame(['ditindak', 'ditindak'], DB::table('content_reports')->pluck('status')->all());
        $this->post_($moderator, "/moderation/reports/{$second}/resolve", ['action' => 'tolak'])->assertStatus(409)->assertJsonPath('code', 'report_already_resolved');
        $this->assertSame(1, app(Violations::class)->countInMonth($author->memberProfile->id, '2026-12'));
        $this->assertSame(0, app(Violations::class)->countInMonth($author->memberProfile->id, '2027-01'));

        $violation = DB::table('content_violations')->value('id');
        $this->post_($moderator, "/moderation/violations/{$violation}/revoke", ['reason' => 'Keliru.'])->assertOk();
        $this->assertSame(0, app(Violations::class)->countInMonth($author->memberProfile->id, '2026-12'));
    }

    public function test_violation_month_follows_jakarta(): void
    {
        $author = $this->writer();
        $moderator = $this->moderator($this->chapterA);
        // 1 Januari 00.30 WIB masih 31 Desember di UTC.
        Carbon::setTestNow('2027-01-01 00:30:00 Asia/Jakarta');
        $id = $this->listing($author);
        $this->post_($moderator, "/listings/{$id}/hide", ['reason' => 'x', 'violation_category' => 'spam'])->assertOk();

        $this->assertSame(1, app(Violations::class)->countInMonth($author->memberProfile->id, '2027-01'));
        $this->assertSame(0, app(Violations::class)->countInMonth($author->memberProfile->id, '2026-12'));
    }

    public function test_report_rules(): void
    {
        $author = $this->writer();
        $reporter = $this->writer($this->chapterB);
        $closed = $this->thread($author, $this->category($this->chapterA, 'chapter'));
        $open = $this->thread($author, $this->category());
        $data = fn (int $id) => ['target_type' => 'thread', 'target_id' => $id, 'reason' => 'spam'];

        $this->post_($reporter, '/reports', $data($closed))->assertNotFound();
        $this->post_($reporter, '/reports', $data($open))->assertCreated();
        $this->post_($reporter, '/reports', $data($open))->assertStatus(409)->assertJsonPath('code', 'report_exists');
        $this->post_($author, '/reports', $data($open))->assertUnprocessable();
        $this->post_($reporter, '/reports', ['target_type' => 'user', 'target_id' => $author->memberProfile->id, 'reason' => 'kasar'])->assertCreated();
        $this->assertSame(2, $this->get_($reporter, '/me/reports')->assertOk()->json('meta.total'));
    }

    public function test_national_moderator_can_restrict_posting(): void
    {
        $national = $this->moderator($this->national, 'moderator_pusat');
        $member = $this->writer();
        $category = $this->category();
        $data = ['title' => 'A', 'body' => 'B'];
        $restriction = ['member_id' => $member->memberProfile->id, 'days' => 7, 'reason' => 'Spam berulang.'];

        $this->post_($this->moderator($this->chapterA), '/moderation/restrictions', $restriction)->assertForbidden();
        $id = $this->post_($national, '/moderation/restrictions', $restriction)->assertCreated()->json('data.id');
        $this->post_($member, "/forum/categories/{$category->id}/threads", $data)->assertForbidden()->assertJsonPath('code', 'posting_restricted');
        $this->post_($national, "/moderation/restrictions/{$id}/lift")->assertOk();
        $this->post_($member, "/forum/categories/{$category->id}/threads", $data)->assertCreated();
    }

    public function test_arrears_chapter_reports_go_to_national(): void
    {
        $moderator = $this->moderator($this->chapterA);
        $national = $this->moderator($this->national, 'moderator_pusat');
        $id = $this->report($this->writer(), 'thread', $this->thread($this->writer(), $this->category($this->chapterA)));
        $this->chapterA->update(['status' => 'menunggak', 'status_reason' => 'Iuran belum dibayar.', 'status_source' => 'iuran']);

        $this->get_($moderator, '/moderation/reports')->assertForbidden();
        $this->assertSame([$id], $this->queue($national));
    }
}
