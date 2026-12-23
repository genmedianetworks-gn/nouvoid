<?php

namespace Tests\Feature\Governance;

use Illuminate\Support\Facades\DB;

class DecisionTest extends Stage6TestCase
{
    public function test_a_manual_decision_is_audited_and_only_the_affected_person_can_appeal(): void
    {
        $regional = $this->officer($this->west, 'ketua_regional');
        $centre = $this->officer($this->national, 'ketua_pusat');
        $member = $this->member();
        $payload = ['type' => 'lainnya', 'subject_label' => 'Teguran', 'member_number' => $member->member_number, 'basis' => 'Melanggar aturan'];

        $this->api($regional, 'POST', "/organizations/{$this->east->id}/decisions", $payload)->assertForbidden();
        $id = $this->api($regional, 'POST', "/organizations/{$this->west->id}/decisions", $payload)->assertCreated()->json('data.id');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'decision.recorded')->count());

        $this->api($this->memberUser($this->chapterB), 'GET', "/decisions/{$id}")->assertNotFound();
        $this->api($centre, 'POST', "/decisions/{$id}/appeals", ['reason' => 'x'])->assertForbidden();
        $appeal = $this->api($member->user, 'POST', "/decisions/{$id}/appeals", ['reason' => 'x'])->assertCreated()->json('data.id');
        $this->api($centre, 'POST', "/appeals/{$appeal}/decide", ['result' => 'dikabulkan', 'note' => 'Dicabut', 'restoration' => 'Teguran dihapus'])
            ->assertOk()->assertJsonPath('data.restoration', 'Teguran dihapus');
    }

    public function test_a_region_cannot_decide_about_another_region(): void
    {
        $regional = $this->officer($this->west, 'ketua_regional');

        $this->api($regional, 'POST', "/organizations/{$this->west->id}/decisions", [
            'type' => 'penangguhan', 'subject_label' => 'x', 'subject_organization_id' => $this->chapterEast->id, 'basis' => 'x',
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_subject');
    }
}
