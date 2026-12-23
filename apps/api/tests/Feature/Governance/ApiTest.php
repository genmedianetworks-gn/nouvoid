<?php

namespace Tests\Feature\Governance;

use App\Models\User;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\Role;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Models\OrgUnit;

class ApiTest extends GovernanceTestCase
{
    private const TERM = ['name' => '2027-2029', 'starts_on' => '2026-12-01', 'ends_on' => '2029-12-31'];

    public function test_an_ordinary_user_cannot_create_anything(): void
    {
        $term = $this->term($this->chapterA);
        $position = $this->position($this->chapterA, null);
        $member = $this->member();
        $id = $this->chapterA->id;
        $this->actingAs($member->user);

        $this->postJson("/api/v1/organizations/{$id}/terms", self::TERM)->assertForbidden();
        $this->postJson("/api/v1/organizations/{$id}/units", ['name' => 'Divisi Acara', 'function' => 'acara'])->assertForbidden();
        $this->postJson("/api/v1/organizations/{$id}/positions", ['name' => 'Humas', 'level' => 'inti'])->assertForbidden();
        $this->postJson("/api/v1/terms/{$term->id}/assignments", ['position_id' => $position->id, 'member_number' => $member->member_number])->assertForbidden();
        $this->postJson("/api/v1/organizations/{$id}/head", ['member_number' => $member->member_number, 'mandate_basis' => 'x'])->assertForbidden();
        $this->postJson("/api/v1/terms/{$term->id}/close")->assertForbidden();
        $this->assertSame(0, BoardAssignment::count() + OrgUnit::count());
    }

    public function test_guests_are_rejected(): void
    {
        $this->getJson('/api/v1/me/permissions')->assertUnauthorized();
        $this->postJson('/api/v1/terms/abc/close')->assertNotFound();
        $this->getJson('/api/v1/organizations/99999999999999999999/board')->assertNotFound();
        $this->getJson("/api/v1/organizations/{$this->chapterA->id}/board")->assertUnauthorized();
    }

    public function test_a_chapter_head_builds_the_chapter_board_with_their_own_titles(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $member = $this->member();
        $id = $this->chapterA->id;
        $this->actingAs($head);
        $role = Role::query()->where('code', 'bendahara_chapter')->value('id');

        $positionId = $this->postJson("/api/v1/organizations/{$id}/positions", [
            'name' => 'Juru Kas', 'level' => 'inti', 'role_id' => $role,
        ])->assertCreated()->json('data.id');
        $term = Term::query()->where('organization_id', $id)->sole();
        $assignmentId = $this->postJson("/api/v1/terms/{$term->id}/assignments", [
            'position_id' => $positionId, 'member_number' => $member->member_number,
        ])->assertCreated()->json('data.id');

        $this->actingAs($member->user)->getJson('/api/v1/me/permissions')
            ->assertJsonPath('data.0.position', 'Juru Kas');
        $this->actingAs($head)->postJson("/api/v1/assignments/{$assignmentId}/end", ['reason' => 'Ganti'])->assertOk();
        $this->getJson("/api/v1/organizations/{$id}/board?term_id={$term->id}")
            ->assertOk()->assertJsonCount(2, 'data.assignments');
        $this->assertSame(1, AuditLog::where('action', 'assignment.ended')->count());
    }

    public function test_client_supplied_role_or_organization_changes_nothing(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $position = $this->position($this->chapterB, null);
        $term = $this->term($this->chapterB);
        $member = $this->member($this->chapterB);
        $this->actingAs($head);

        $fake = ['role' => 'ketua_pusat', 'organization_id' => $this->chapterA->id, 'permissions' => ['assignments.manage']];
        $this->postJson("/api/v1/terms/{$term->id}/assignments", $fake + [
            'position_id' => $position->id, 'member_number' => $member->member_number,
        ])->assertForbidden();
        $this->withHeaders(['X-Organization-Id' => (string) $this->chapterB->id, 'X-Role' => 'ketua_chapter'])
            ->postJson("/api/v1/organizations/{$this->chapterB->id}/positions", $fake + ['name' => 'X', 'level' => 'inti'])
            ->assertForbidden();

        // Organisasi diambil dari alamat, bukan dari isi kiriman.
        $this->postJson("/api/v1/organizations/{$this->chapterA->id}/positions", [
            'name' => 'Humas', 'level' => 'inti', 'organization_id' => $this->chapterB->id,
        ])->assertCreated();
        $this->assertSame($this->chapterA->id, Position::query()->where('name', 'Humas')->value('organization_id'));
    }

    public function test_a_chapter_head_cannot_appoint_a_head_or_extend_their_own_term(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $term = Term::query()->sole();
        $assignment = BoardAssignment::query()->sole();
        $member = $this->member();
        $this->actingAs($head);
        $role = Role::query()->where('code', 'ketua_chapter')->value('id');

        $this->postJson("/api/v1/organizations/{$this->chapterA->id}/head", ['member_number' => $member->member_number, 'mandate_basis' => 'x'])->assertForbidden();
        $this->postJson("/api/v1/assignments/{$assignment->id}/end")->assertForbidden();
        $this->patchJson("/api/v1/terms/{$term->id}", ['ends_on' => '2040-01-01'])->assertForbidden();
        $this->postJson("/api/v1/terms/{$term->id}/close")->assertForbidden();
        $this->postJson("/api/v1/organizations/{$this->chapterA->id}/positions", ['name' => 'Ketua 2', 'level' => 'inti', 'role_id' => $role])
            ->assertStatus(422)->assertJsonPath('code', 'head_position_reserved');

        $draft = $this->postJson("/api/v1/organizations/{$this->chapterA->id}/terms", self::TERM)->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/terms/{$draft}", ['name' => 'Periode Baru'])->assertOk();
        $this->postJson("/api/v1/terms/{$draft}/activate")->assertForbidden();
    }

    public function test_the_regional_recognizes_a_chapter_head_and_the_old_board_stays_readable(): void
    {
        $regionalHead = $this->officer($this->west, 'ketua_regional');
        $this->assign($this->position($this->chapterA, 'bendahara_chapter'), $this->term($this->chapterA, [
            'name' => 'Lama', 'starts_on' => '2024-01-01', 'ends_on' => '2025-12-31',
        ]), $this->member());
        $member = $this->member();
        $this->actingAs($regionalHead);
        $url = "/api/v1/organizations/{$this->chapterA->id}/head";

        $this->postJson($url, ['member_number' => $member->member_number])->assertStatus(422);
        $this->postJson($url, ['member_number' => $member->member_number, 'mandate_basis' => 'Rapat chapter'])
            ->assertStatus(422)->assertJsonPath('code', 'term_required');
        $this->postJson($url, ['member_number' => $member->member_number, 'mandate_basis' => 'Rapat chapter', 'term' => self::TERM])
            ->assertCreated()->assertJsonPath('data.position', 'Ketua');

        $this->postJson($url, ['member_number' => $this->member()->member_number, 'mandate_basis' => 'x'])
            ->assertStatus(409)->assertJsonPath('code', 'head_exists');
        $this->assertSame('selesai', Term::query()->where('name', 'Lama')->value('status'));
        $this->assertSame(2, BoardAssignment::query()->where('organization_id', $this->chapterA->id)->count());
        $this->actingAs($member->user)->getJson('/api/v1/me/permissions')->assertJsonCount(1, 'data');

        $this->actingAs($regionalHead)->postJson("/api/v1/organizations/{$this->chapterEast->id}/head", [
            'member_number' => $this->member($this->chapterEast)->member_number, 'mandate_basis' => 'x', 'term' => self::TERM,
        ])->assertForbidden();
    }

    public function test_officers_must_come_from_the_right_area(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $term = Term::query()->sole();
        $position = $this->position($this->chapterA, null);
        $outsider = $this->member($this->chapterB);

        $this->actingAs($head)->postJson("/api/v1/terms/{$term->id}/assignments", [
            'position_id' => $position->id, 'member_number' => $outsider->member_number,
        ])->assertStatus(422)->assertJsonPath('code', 'member_not_eligible');
    }

    public function test_the_system_admin_appoints_the_national_board_and_nothing_else(): void
    {
        $this->actingAs($this->admin());
        $member = $this->member();
        $id = $this->national->id;

        $termId = $this->postJson("/api/v1/organizations/{$id}/terms", self::TERM)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/terms/{$termId}/activate")->assertOk()->assertJsonPath('data.status', 'aktif');
        $this->postJson("/api/v1/organizations/{$id}/head", [
            'member_number' => $member->member_number, 'mandate_basis' => 'Keputusan pendiri',
        ])->assertCreated();

        $this->actingAs($member->user)->getJson('/api/v1/me/permissions')->assertJsonPath('data.0.organization.id', $id);
        $this->actingAs($this->admin());
        $this->postJson("/api/v1/organizations/{$this->chapterA->id}/terms", self::TERM)->assertForbidden();
        $this->postJson("/api/v1/organizations/{$this->west->id}/head", [
            'member_number' => $member->member_number, 'mandate_basis' => 'x', 'term' => self::TERM,
        ])->assertForbidden();
        $this->patchJson("/api/v1/terms/{$termId}", ['ends_on' => '2040-01-01'])->assertForbidden();
        $this->assertGreaterThanOrEqual(3, AuditLog::count());
    }

    public function test_a_revoked_admin_loses_access(): void
    {
        $admin = $this->admin();
        SystemAdmin::query()->update(['revoked_at' => now()]);

        $this->actingAs($admin)->postJson("/api/v1/organizations/{$this->national->id}/terms", self::TERM)->assertForbidden();
    }

    public function test_the_server_commands_manage_admins_and_national_term_dates(): void
    {
        $user = User::factory()->create(['email' => 'admin@example.test']);
        $term = $this->term($this->national);

        $this->artisan('governance:grant-admin', ['email' => 'admin@example.test'])->assertSuccessful();
        $this->assertTrue(SystemAdmin::isActive($user));
        $this->artisan('governance:grant-admin', ['email' => 'admin@example.test', '--revoke' => true])->assertSuccessful();
        $this->assertFalse(SystemAdmin::isActive($user));
        $this->artisan('governance:set-national-term', ['term' => $term->id, '--ends-on' => '2030-01-01'])->assertSuccessful();
        $this->assertSame('2030-01-01', $term->refresh()->ends_on->toDateString());
        $this->artisan('governance:set-national-term', ['term' => $this->term($this->chapterA)->id, '--ends-on' => '2030-01-01'])->assertFailed();
    }

    public function test_members_see_the_active_board_without_personal_data(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $visitor = $this->member($this->chapterB)->user;
        $url = "/api/v1/organizations/{$this->chapterA->id}/board";

        // Akun publik yang bukan anggota tidak melihat susunan pengurus.
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();

        $response = $this->actingAs($visitor)->getJson($url)->assertOk()->assertJsonCount(1, 'data.assignments');
        $this->assertSame(
            ['id', 'position', 'unit', 'level', 'member_name', 'starts_on', 'ends_on'],
            array_keys($response->json('data.assignments.0')),
        );
        foreach ([$head->email, $head->memberProfile->member_number] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
        $this->getJson($url.'?term_id='.Term::query()->sole()->id)->assertForbidden();
        $this->getJson("/api/v1/organizations/{$this->chapterA->id}/terms")->assertForbidden();
        $this->getJson("/api/v1/organizations/{$this->chapterA->id}/status")->assertForbidden();

        $this->chapterA->update(['status' => 'nonaktif']);
        $this->getJson($url)->assertNotFound();
    }

    public function test_units_and_positions_cannot_be_changed_across_organizations(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $unit = OrgUnit::query()->create(['organization_id' => $this->chapterB->id, 'name' => 'Acara', 'function' => 'acara']);
        $position = $this->position($this->chapterB, null);
        $this->actingAs($head);

        $this->patchJson("/api/v1/units/{$unit->id}", ['name' => 'Ubah'])->assertForbidden();
        $this->patchJson("/api/v1/positions/{$position->id}", ['name' => 'Ubah'])->assertForbidden();
        $this->postJson("/api/v1/organizations/{$this->chapterA->id}/positions", [
            'name' => 'Koordinator', 'level' => 'divisi', 'org_unit_id' => $unit->id,
        ])->assertStatus(422);
    }
}
