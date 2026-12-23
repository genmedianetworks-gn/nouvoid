<?php

namespace Tests\Feature\Governance;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Term;
use App\Modules\Membership\Actions\TransferChapter;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;
use Illuminate\Support\Carbon;

class EffectivePermissionsTest extends GovernanceTestCase
{
    private function allows(User $user, Permission $permission, Organization $organization): bool
    {
        return app(EffectivePermissions::class)->allows($user, $permission, $organization);
    }

    public function test_a_chapter_head_gets_exactly_the_derived_permissions_on_their_chapter(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');

        $data = $this->actingAs($head)->getJson('/api/v1/me/permissions')->assertOk()->json('data');

        $this->assertCount(1, $data);
        $this->assertSame($this->chapterA->id, $data[0]['organization']['id']);
        $this->assertEqualsCanonicalizing([
            'units.manage', 'positions.manage', 'terms.manage', 'assignments.manage', 'content.moderate',
            'events.manage', 'forum_categories.manage', 'merchandise.sell',
            'payments.verify', 'reports.publish', 'org.view_status_reason', 'org_bills.pay',
            'member_registrations.decide', 'members.view', 'documents.manage',
        ], array_column($data[0]['permissions'], 'code'));
        $this->assertSame(['sendiri'], array_values(array_unique(array_column($data[0]['permissions'], 'scope'))));
    }

    public function test_a_chapter_officer_cannot_touch_another_chapter(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');

        $this->assertTrue($this->allows($head, Permission::ManageAssignments, $this->chapterA));
        foreach ([$this->chapterB, $this->west, $this->national] as $other) {
            $this->assertFalse($this->allows($head, Permission::ManageAssignments, $other));
        }
    }

    public function test_a_regional_head_reaches_only_chapters_of_that_region(): void
    {
        $head = $this->officer($this->west, 'ketua_regional');

        $this->assertTrue($this->allows($head, Permission::RecognizeChapterHead, $this->chapterB));
        $this->assertFalse($this->allows($head, Permission::RecognizeChapterHead, $this->chapterEast));
        $this->assertFalse($this->allows($head, Permission::ManageAssignments, $this->chapterA));
    }

    public function test_rights_end_with_the_term_even_while_it_is_still_marked_active(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');

        Carbon::setTestNow('2028-12-31 23:00:00 Asia/Jakarta');
        $this->assertTrue($this->allows($head, Permission::ManageAssignments, $this->chapterA));
        Carbon::setTestNow('2029-01-01 00:30:00 Asia/Jakarta');
        $this->assertFalse($this->allows($head, Permission::ManageAssignments, $this->chapterA));
    }

    public function test_a_closed_term_or_an_ended_or_future_assignment_gives_nothing(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        Term::query()->update(['status' => 'selesai']);
        $this->assertFalse($this->allows($head, Permission::ManageAssignments, $this->chapterA));

        Term::query()->update(['status' => 'aktif']);
        BoardAssignment::query()->update(['status' => 'selesai', 'ends_on' => '2026-12-22']);
        $this->assertFalse($this->allows($head, Permission::ManageAssignments, $this->chapterA));

        $future = $this->member();
        $this->assign($this->position($this->chapterA, 'bendahara_chapter'), Term::query()->sole(), $future, ['starts_on' => '2027-01-01']);
        $this->assertFalse($this->allows($future->user, Permission::VerifyPayments, $this->chapterA));
        $this->actingAs($future->user)->getJson('/api/v1/me/permissions')->assertExactJson(['data' => []]);
    }

    public function test_moving_to_another_chapter_removes_rights_in_the_old_one(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');

        app(TransferChapter::class)->handle($head->memberProfile, $this->chapterB, Carbon::now());

        $this->assertFalse($this->allows($head, Permission::ManageAssignments, $this->chapterA));
        $this->assertFalse($this->allows($head, Permission::ManageAssignments, $this->chapterB));
    }

    public function test_an_inactive_member_has_no_rights(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $head->memberProfile->forceFill(['status' => 'ditangguhkan'])->save();

        $this->assertFalse($this->allows($head, Permission::ManageAssignments, $this->chapterA));
    }

    public function test_a_suspended_organization_leaves_only_the_status_reason(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $this->chapterA->update(['status' => 'ditangguhkan', 'status_reason' => 'Berkas belum lengkap']);

        $this->assertFalse($this->allows($head, Permission::ManageAssignments, $this->chapterA));
        $this->actingAs($head)->getJson("/api/v1/organizations/{$this->chapterA->id}/status")
            ->assertOk()->assertExactJson(['data' => [
                'status' => 'ditangguhkan', 'status_reason' => 'Berkas belum lengkap', 'has_voting_right' => false, 'overdue' => [],
            ]]);
    }

    /** Keputusan Stage 3B: menunggak menutup fitur organisasi, tagihan tetap bisa dibayar. */
    public function test_an_organization_in_arrears_loses_management_but_can_still_pay(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $this->chapterA->update(['status' => 'menunggak', 'status_reason' => 'Iuran']);

        $this->assertFalse($this->allows($head, Permission::ManageAssignments, $this->chapterA));
        $this->assertTrue($this->allows($head, Permission::PayOrgBills, $this->chapterA));
        $this->assertTrue($this->allows($head, Permission::ViewStatusReason, $this->chapterA));
    }

    public function test_only_the_central_mitra_division_gets_partner_permissions(): void
    {
        $unit = fn (string $function) => OrgUnit::query()->create([
            'organization_id' => $this->national->id, 'name' => "Divisi {$function}", 'function' => $function,
        ]);
        $mitra = $this->officer($this->national, 'divisi_mitra', $unit('mitra'));
        // Role mitra yang ditempel pada unit lain tidak berlaku.
        $events = $this->officer($this->national, 'divisi_mitra', $unit('acara'));

        $this->assertTrue($this->allows($mitra, Permission::ReviewPartnerDocuments, $this->national));
        $this->assertFalse($this->allows($events, Permission::ReviewPartnerDocuments, $this->national));
        $this->assertFalse($this->allows($mitra, Permission::ManageAssignments, $this->national));

        OrgUnit::query()->where('function', 'mitra')->update(['status' => 'nonaktif']);
        $this->assertFalse($this->allows($mitra, Permission::ReviewPartnerDocuments, $this->national));
    }
}
