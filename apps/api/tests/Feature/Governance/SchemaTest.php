<?php

namespace Tests\Feature\Governance;

use App\Modules\Governance\Models\AuditLog;
use Illuminate\Support\Facades\DB;

class SchemaTest extends GovernanceTestCase
{
    public function test_two_running_terms_for_one_organization_are_rejected(): void
    {
        $this->term($this->chapterA);
        $this->term($this->chapterB);

        $this->assertRejectedByDatabase('terms_one_running_per_organization', fn () => $this->term($this->chapterA));
        $this->assertRejectedByDatabase('terms_one_running_per_organization', fn () => $this->term($this->chapterA, ['status' => 'pemilihan']));
        $this->term($this->chapterA, ['status' => 'draf']);
    }

    public function test_a_chapter_position_cannot_carry_a_national_role(): void
    {
        $this->assertRejectedByDatabase('positions_role_foreign', fn () => $this->position($this->chapterA, 'ketua_pusat'));
    }

    public function test_an_assignment_cannot_mix_organizations(): void
    {
        $member = $this->member();
        $position = $this->position($this->chapterB, 'bendahara_chapter');
        $term = $this->term($this->chapterA);

        $this->assertRejectedByDatabase('board_assignments_position_foreign', fn () => $this->assign($position, $term, $member));
    }

    public function test_only_one_active_head_per_term(): void
    {
        $term = $this->term($this->chapterA);
        $this->assign($this->position($this->chapterA, 'ketua_chapter'), $term, $this->member());
        $second = $this->position($this->chapterA, 'ketua_chapter');
        $member = $this->member();

        $this->assertRejectedByDatabase('board_assignments_one_head', fn () => $this->assign($second, $term, $member));
    }

    public function test_assignment_history_cannot_be_deleted_or_rewritten(): void
    {
        $assignment = $this->assign($this->position($this->chapterA, null), $this->term($this->chapterA), $this->member());
        $other = $this->member();

        $this->assertRejectedByDatabase('riwayat board_assignments', fn () => $assignment->delete());
        $this->assertRejectedByDatabase('riwayat board_assignments', fn () => DB::table('board_assignments')
            ->where('id', $assignment->id)->update(['member_profile_id' => $other->id]));
    }

    public function test_audit_logs_are_append_only(): void
    {
        $log = AuditLog::query()->create(['action' => 'uji', 'subject_type' => 'terms', 'subject_id' => 1]);

        $this->assertRejectedByDatabase('audit_logs hanya bertambah', fn () => $log->delete());
        $this->assertRejectedByDatabase('audit_logs hanya bertambah', fn () => $log->update(['action' => 'lain']));
    }
}
