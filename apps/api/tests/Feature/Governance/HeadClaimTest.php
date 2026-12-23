<?php

namespace Tests\Feature\Governance;

use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\ChapterHeadClaim;
use App\Modules\Governance\Models\Decision;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class HeadClaimTest extends Stage6TestCase
{
    private function submit($user, array $data = [])
    {
        return $this->api($user, 'POST', "/organizations/{$this->chapterA->id}/head-claims", $this->claimData($data));
    }

    private function headPermissions($user): array
    {
        return $this->api($user, 'GET', '/me/permissions')->assertOk()->json('data.*.permissions.*.code');
    }

    public function test_a_head_has_no_rights_until_the_region_and_the_centre_both_agree(): void
    {
        $regional = $this->officer($this->west, 'ketua_regional');
        $centre = $this->officer($this->national, 'ketua_pusat');
        $candidate = $this->memberUser();

        $claim = $this->submit($candidate, ['evidence' => $this->pdf()])->assertCreated()->assertJsonPath('data.status', 'screening')->json('data.id');
        $this->assertSame([], $this->headPermissions($candidate));
        $this->api($centre, 'POST', "/head-claims/{$claim}/moderate", ['decision' => 'setuju'])->assertStatus(409);

        $this->api($regional, 'POST', "/head-claims/{$claim}/screen", ['decision' => 'setuju'])->assertOk()->assertJsonPath('data.status', 'moderasi');
        $this->assertSame([], $this->headPermissions($candidate));
        $this->api($regional, 'POST', "/head-claims/{$claim}/moderate", ['decision' => 'setuju'])->assertForbidden();

        $this->api($centre, 'POST', "/head-claims/{$claim}/moderate", ['decision' => 'setuju'])->assertOk()->assertJsonPath('data.status', 'disetujui');
        $codes = $this->headPermissions($candidate);
        foreach (['assignments.manage', 'payments.verify', 'reports.publish'] as $code) {
            $this->assertContains($code, $codes);
        }
    }

    public function test_the_centre_cannot_skip_the_region_and_the_old_direct_route_is_closed(): void
    {
        $centre = $this->officer($this->national, 'ketua_pusat');
        $candidate = $this->member();
        $claim = $this->submit($candidate->user)->assertCreated()->json('data.id');

        $this->api($centre, 'POST', "/head-claims/{$claim}/screen", ['decision' => 'setuju'])->assertForbidden();
        $this->api($centre, 'POST', "/organizations/{$this->chapterA->id}/head", ['member_number' => $candidate->member_number, 'mandate_basis' => 'x'])
            ->assertStatus(409)->assertJsonPath('code', 'use_head_claim');
    }

    public function test_rejection_needs_a_reason_and_can_be_appealed_to_someone_else(): void
    {
        $regional = $this->officer($this->west, 'ketua_regional');
        $centre = $this->officer($this->national, 'ketua_pusat');
        $candidate = $this->memberUser();
        $claim = $this->submit($candidate)->json('data.id');

        $this->api($regional, 'POST', "/head-claims/{$claim}/screen", ['decision' => 'tolak'])
            ->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->api($regional, 'POST', "/head-claims/{$claim}/screen", ['decision' => 'tolak', 'reason' => 'Mandat tidak lengkap'])->assertOk();

        $decision = Decision::query()->sole();
        $this->assertSame('penolakan_ketua', $decision->type);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'decision.recorded')->count());

        $appeal = $this->api($candidate, 'POST', "/decisions/{$decision->id}/appeals", ['reason' => 'Berkas sudah dilengkapi'])
            ->assertCreated()->json('data.id');
        $this->api($candidate, 'POST', "/decisions/{$decision->id}/appeals", ['reason' => 'lagi'])->assertStatus(409);

        $payload = ['result' => 'dikabulkan', 'note' => 'Diperiksa ulang'];
        $this->api($regional, 'POST', "/appeals/{$appeal}/decide", $payload)->assertForbidden()->assertJsonPath('code', 'reviewer_is_decider');
        $this->api($this->supervisor(), 'POST', "/appeals/{$appeal}/decide", $payload)->assertNotFound();
        $this->api($centre, 'GET', '/appeals')->assertOk()->assertJsonPath('data.0.id', $appeal);
        $this->api($centre, 'POST', "/appeals/{$appeal}/decide", $payload)->assertOk();

        $this->assertSame('screening', ChapterHeadClaim::query()->findOrFail($claim)->status);
        $this->api($candidate, 'GET', '/me/appeals')->assertJsonPath('data.0.status', 'dikabulkan');
        $this->api($centre, 'POST', "/appeals/{$appeal}/decide", $payload)->assertStatus(409)->assertJsonPath('code', 'already_decided');
    }

    public function test_a_rejection_by_the_centre_is_reviewed_by_the_supervisory_board(): void
    {
        $regional = $this->officer($this->west, 'ketua_regional');
        $centre = $this->officer($this->national, 'ketua_pusat');
        $candidate = $this->memberUser();
        $claim = $this->submit($candidate)->json('data.id');
        $this->api($regional, 'POST', "/head-claims/{$claim}/screen", ['decision' => 'setuju']);
        $this->api($centre, 'POST', "/head-claims/{$claim}/moderate", ['decision' => 'tolak', 'reason' => 'Sengketa'])->assertOk();
        $decision = Decision::query()->sole();
        $appeal = $this->api($candidate, 'POST', "/decisions/{$decision->id}/appeals", ['reason' => 'x'])->json('data.id');

        $this->api($this->supervisor(), 'POST', "/appeals/{$appeal}/decide", ['result' => 'ditolak', 'note' => 'Tetap'])->assertOk();
        $this->assertSame('ditolak', ChapterHeadClaim::query()->findOrFail($claim)->status);
    }

    public function test_the_database_refuses_the_decider_as_reviewer(): void
    {
        $regional = $this->officer($this->west, 'ketua_regional');
        $candidate = $this->memberUser();
        $claim = $this->submit($candidate)->json('data.id');
        $this->api($regional, 'POST', "/head-claims/{$claim}/screen", ['decision' => 'tolak', 'reason' => 'x']);
        $decision = Decision::query()->sole();
        $appeal = $this->api($candidate, 'POST', "/decisions/{$decision->id}/appeals", ['reason' => 'x'])->json('data.id');

        $this->assertRejectedByDatabase('appeals_reviewer_not_decider', fn () => DB::table('appeals')->where('id', $appeal)
            ->update(['status' => 'ditolak', 'reviewer_user_id' => $regional->id, 'decided_at' => now()]));
        $this->assertRejectedByDatabase('decisions hanya bertambah', fn () => DB::table('decisions')->update(['basis' => 'lain']));
    }

    public function test_the_appeal_window_closes_at_the_end_of_the_last_day(): void
    {
        $regional = $this->officer($this->west, 'ketua_regional');
        $candidate = $this->memberUser();
        $claim = $this->submit($candidate)->json('data.id');
        $this->api($regional, 'POST', "/head-claims/{$claim}/screen", ['decision' => 'tolak', 'reason' => 'x']);
        $decision = Decision::query()->sole();

        Carbon::setTestNow('2027-01-06 00:00:00 Asia/Jakarta');
        $this->api($candidate, 'POST', "/decisions/{$decision->id}/appeals", ['reason' => 'x'])
            ->assertStatus(409)->assertJsonPath('code', 'appeal_expired');
        Carbon::setTestNow('2027-01-05 23:59:00 Asia/Jakarta');
        $this->api($candidate, 'POST', "/decisions/{$decision->id}/appeals", ['reason' => 'x'])->assertCreated();
    }

    public function test_claims_are_limited_to_members_of_that_chapter_and_one_at_a_time(): void
    {
        $outsider = $this->memberUser($this->chapterB);
        $this->submit($outsider)->assertForbidden();
        $this->submit($this->memberUser())->assertCreated();
        $this->submit($this->memberUser())->assertStatus(409)->assertJsonPath('code', 'claim_open');

        // Regional lain dan anggota lain tidak melihat klaim.
        $this->api($this->officer($this->east, 'ketua_regional'), 'GET', '/head-claims')->assertOk()->assertJsonCount(0, 'data');
        $claim = ChapterHeadClaim::query()->sole();
        $this->api($outsider, 'POST', "/head-claims/{$claim->id}/screen", ['decision' => 'setuju'])->assertNotFound();
    }

    public function test_approving_a_new_head_keeps_the_old_assignment(): void
    {
        $regional = $this->officer($this->west, 'ketua_regional');
        $centre = $this->officer($this->national, 'ketua_pusat');
        $oldHead = $this->officer($this->chapterA, 'ketua_chapter');
        $old = BoardAssignment::query()->where('organization_id', $this->chapterA->id)->sole();
        $candidate = $this->memberUser();

        $claim = $this->submit($candidate)->assertCreated()->json('data.id');
        $this->api($regional, 'POST', "/head-claims/{$claim}/screen", ['decision' => 'setuju']);
        $this->api($centre, 'POST', "/head-claims/{$claim}/moderate", ['decision' => 'setuju'])->assertOk();

        $new = BoardAssignment::query()->where('organization_id', $this->chapterA->id)->where('status', 'aktif')->sole();
        $this->assertSame($old->id, $new->replaces_assignment_id);
        $this->assertSame('selesai', $old->fresh()->status);
        $this->assertSame([], $this->headPermissions($oldHead));
    }
}
