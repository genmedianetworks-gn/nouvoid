<?php

namespace Tests\Feature\Governance;

use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Organization\Models\OrgUnit;
use Illuminate\Support\Carbon;

class BoardChangeTest extends Stage6TestCase
{
    public function test_a_mid_term_replacement_is_a_new_assignment(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $term = $this->chapterA->id;
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $old = BoardAssignment::query()->where('organization_id', $term)->where('is_head', false)->sole();
        $next = $this->member();

        $this->api($head, 'POST', "/assignments/{$old->id}/replace", ['member_number' => $next->member_number, 'reason' => 'Pindah kota'])
            ->assertCreated()->assertJsonPath('data.replaces_assignment_id', $old->id);

        $this->assertSame('selesai', $old->fresh()->status);
        $this->assertSame(3, BoardAssignment::query()->where('organization_id', $this->chapterA->id)->count());
        $this->assertContains('cash.record', $this->api($next->user, 'GET', '/me/permissions')->json('data.*.permissions.*.code'));
        $this->assertSame([], $this->api($treasurer, 'GET', '/me/permissions')->json('data'));
    }

    public function test_a_freely_named_position_can_carry_the_treasurer_role(): void
    {
        $position = $this->position($this->chapterA, 'bendahara_chapter', name: 'Juru Uang');
        $holder = $this->member();
        $this->assign($position, $this->term($this->chapterA), $holder);

        $this->assertContains('cash.record', $this->api($holder->user, 'GET', '/me/permissions')->json('data.*.permissions.*.code'));
    }

    public function test_rights_end_with_the_term_while_history_stays(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $term = BoardAssignment::query()->sole()->term_id;
        $this->term($this->west, ['ends_on' => '2030-12-31']);
        $regional = $this->officer($this->west, 'ketua_regional');

        Carbon::setTestNow('2028-12-31 23:00:00 Asia/Jakarta');
        $this->api($head, 'GET', "/organizations/{$this->chapterA->id}/terms")->assertOk();
        Carbon::setTestNow('2029-01-01 00:30:00 Asia/Jakarta');
        $this->api($head, 'GET', "/organizations/{$this->chapterA->id}/terms")->assertForbidden();
        $this->api($regional, 'GET', "/organizations/{$this->chapterA->id}/board?term_id={$term}")
            ->assertOk()->assertJsonCount(1, 'data.assignments');
    }

    public function test_the_supervisory_board_has_no_daily_management_rights(): void
    {
        $member = $this->supervisor();
        $id = $this->national->id;

        // elections.organize: dewan pengawas membentuk panitia munas (Stage 6B).
        $this->assertSame(['appeals.review', 'elections.organize'], $this->api($member, 'GET', '/me/permissions')->json('data.*.permissions.*.code'));
        $this->api($member, 'GET', "/organizations/{$id}/accounts")->assertNotFound();
        $this->api($member, 'POST', "/organizations/{$id}/expenses", [])->assertNotFound();
        $this->assertSame([], $this->api($member, 'GET', '/me/finance')->json('data'));
        $this->api($member, 'GET', "/organizations/{$id}/terms")->assertForbidden();
    }

    public function test_only_the_system_admin_fills_the_supervisory_board_and_it_is_not_combined_with_office(): void
    {
        $centre = $this->officer($this->national, 'ketua_pusat');
        $admin = $this->admin();
        $id = $this->national->id;
        $payload = ['name' => 'Dewan pengawas', 'function' => 'pengawas'];

        $this->api($centre, 'POST', "/organizations/{$id}/units", $payload)->assertForbidden();
        $unit = $this->api($admin, 'POST', "/organizations/{$id}/units", $payload)->assertCreated()->json('data.id');
        $this->api($centre, 'PATCH', "/units/{$unit}", ['status' => 'nonaktif'])->assertForbidden();

        $role = $this->api($admin, 'GET', '/roles?organization_type=nasional')->assertOk()->json('data');
        $positionData = ['name' => 'Anggota pengawas', 'level' => 'divisi', 'org_unit_id' => $unit,
            'role_id' => collect($role)->firstWhere('code', 'dewan_pengawas')['id']];
        $this->api($centre, 'POST', "/organizations/{$id}/positions", $positionData)->assertForbidden();
        $position = $this->api($admin, 'POST', "/organizations/{$id}/positions", $positionData)->assertCreated()->json('data.id');

        $term = BoardAssignment::query()->where('organization_id', $id)->sole()->term_id;
        $assign = ['position_id' => $position, 'member_number' => $this->member()->member_number];
        $this->api($centre, 'POST', "/terms/{$term}/assignments", $assign)->assertForbidden();
        $this->api($admin, 'POST', "/terms/{$term}/assignments", $assign)->assertCreated()->assertJsonPath('data.supervisory', true);

        $headNumber = $centre->memberProfile->member_number;
        $this->api($admin, 'POST', "/terms/{$term}/assignments", ['position_id' => $position, 'member_number' => $headNumber])
            ->assertStatus(409)->assertJsonPath('code', 'supervisory_conflict');
    }

    public function test_only_unused_records_can_be_deleted(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $draft = $this->term($this->chapterA, ['name' => 'Draf', 'status' => 'draf']);
        $unit = OrgUnit::query()->create(['organization_id' => $this->chapterA->id, 'name' => 'Acara', 'function' => 'acara']);
        $used = BoardAssignment::query()->sole();
        $spare = $this->position($this->chapterA, null);

        $this->api($head, 'DELETE', "/terms/{$draft->id}")->assertNoContent();
        $this->api($head, 'DELETE', "/units/{$unit->id}")->assertNoContent();
        $this->api($head, 'DELETE', "/positions/{$spare->id}")->assertNoContent();
        $this->api($head, 'DELETE', "/positions/{$used->position_id}")->assertStatus(409);
        $this->api($head, 'DELETE', "/terms/{$used->term_id}")->assertForbidden();
    }
}
