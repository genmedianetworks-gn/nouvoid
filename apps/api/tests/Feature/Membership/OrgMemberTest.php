<?php

namespace Tests\Feature\Membership;

use App\Modules\Membership\Actions\JoinChapter;
use App\Modules\Membership\Actions\RecordPrivater;
use App\Modules\Membership\Actions\TransferChapter;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrgMemberTest extends TestCase
{
    use RefreshDatabase;

    private Organization $national;

    private Organization $chapterA;

    private Organization $chapterB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->national = Organization::factory()->nasional()->create();
        $regional = Organization::factory()->regional($this->national)->create();
        $this->chapterA = Organization::factory()->chapter($regional)->create();
        $this->chapterB = Organization::factory()->chapter($regional)->create();
    }

    private function row(MemberProfile $member, Organization $org, array $override = []): array
    {
        return [
            'member_profile_id' => $member->id, 'organization_id' => $org->id,
            'organization_type' => $org->type->value, 'joined_at' => '2026-01-01', 'status' => 'aktif', ...$override,
        ];
    }

    private function assertDomainError(string $code, \Closure $call): void
    {
        try {
            $call();
            $this->fail("Seharusnya gagal dengan {$code}.");
        } catch (DomainError $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    public function test_a_privater_is_recorded_on_the_national_organization_without_a_chapter(): void
    {
        $member = MemberProfile::factory()->privater()->create();

        app(RecordPrivater::class)->handle($member, Carbon::parse('2026-01-01'));

        $this->assertSame($this->national->id, $member->activeMembership->organization_id);
        $this->assertSame(0, $member->memberships()->where('organization_type', 'chapter')->count());
    }

    public function test_a_privater_cannot_join_a_chapter_and_a_chapter_member_is_not_a_privater(): void
    {
        $privater = MemberProfile::factory()->privater()->create();
        $member = MemberProfile::factory()->create();

        $this->assertDomainError('member_type_mismatch', fn () => app(JoinChapter::class)->handle($privater, $this->chapterA, now()));
        $this->assertDomainError('member_type_mismatch', fn () => app(RecordPrivater::class)->handle($member, now()));
    }

    public function test_a_member_cannot_be_active_in_two_chapters(): void
    {
        $member = MemberProfile::factory()->create();
        app(JoinChapter::class)->handle($member, $this->chapterA, now());

        $this->assertDomainError('already_has_membership', fn () => app(JoinChapter::class)->handle($member, $this->chapterB, now()));
        $this->assertRejectedByDatabase('org_members_one_active_per_member', function () use ($member) {
            DB::table('org_members')->insert($this->row($member, $this->chapterB));
        });
    }

    public function test_a_regional_cannot_hold_memberships(): void
    {
        $member = MemberProfile::factory()->create();

        $this->assertRejectedByDatabase('org_members_organization_type_check', function () use ($member) {
            DB::table('org_members')->insert($this->row($member, $this->chapterA->parent));
        });
        $this->assertDomainError('not_a_chapter', fn () => app(JoinChapter::class)->handle($member, $this->chapterA->parent, now()));
    }

    public function test_a_chapter_that_is_not_running_cannot_be_joined(): void
    {
        $member = MemberProfile::factory()->create();
        $this->chapterA->update(['status' => 'nonaktif']);

        $this->assertDomainError('chapter_not_open', fn () => app(JoinChapter::class)->handle($member, $this->chapterA, now()));
    }

    public function test_moving_chapter_keeps_the_old_row(): void
    {
        $member = MemberProfile::factory()->create();
        app(JoinChapter::class)->handle($member, $this->chapterA, Carbon::parse('2026-01-01'));

        app(TransferChapter::class)->handle($member, $this->chapterB, Carbon::parse('2026-06-01'));

        $old = $member->memberships()->where('organization_id', $this->chapterA->id)->sole();
        $this->assertSame('keluar', $old->status);
        $this->assertSame('2026-06-01', $old->left_at->toDateString());
        $this->assertSame($this->chapterB->id, $member->refresh()->activeMembership->organization_id);
        $this->assertSame(2, $member->memberships()->count());
    }

    public function test_a_failed_move_leaves_the_old_membership_active(): void
    {
        $member = MemberProfile::factory()->create();
        app(JoinChapter::class)->handle($member, $this->chapterA, Carbon::parse('2026-06-01'));

        $this->assertDomainError('invalid_date', fn () => app(TransferChapter::class)->handle($member, $this->chapterB, Carbon::parse('2026-01-01')));

        $this->assertSame($this->chapterA->id, $member->activeMembership->organization_id);
    }

    public function test_history_cannot_be_deleted(): void
    {
        $member = MemberProfile::factory()->create();
        app(JoinChapter::class)->handle($member, $this->chapterA, now());

        $this->assertRejectedByDatabase('riwayat org_members tidak boleh dihapus', function () {
            DB::table('org_members')->delete();
        });
    }
}
