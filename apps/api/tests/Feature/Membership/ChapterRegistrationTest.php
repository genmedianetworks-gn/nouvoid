<?php

namespace Tests\Feature\Membership;

use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Facades\DB;

class ChapterRegistrationTest extends RegistrationTestCase
{
    private User $regionalHead;

    private User $regionalTreasurer;

    private User $nationalHead;

    protected function setUp(): void
    {
        parent::setUp();

        $this->regionalHead = $this->officer($this->west, 'ketua_regional');
        $this->regionalTreasurer = $this->officer($this->west, 'bendahara_regional');
        $this->nationalHead = $this->officer($this->national, 'ketua_pusat');
    }

    private function decide(User $user, int $id, string $stage, string $decision = 'setuju', ?string $reason = null)
    {
        return $this->send($user, "/chapter-registrations/{$id}/{$stage}", ['decision' => $decision, 'reason' => $reason]);
    }

    private function newChapter(): ?Organization
    {
        return Organization::query()->where('name', 'Chapter Baru')->first();
    }

    /** Sampai menunggu bayar. @return array{int, int} id pengajuan dan tagihan */
    private function billed(User $user): array
    {
        $id = $this->applyChapter($user)->assertCreated()->json('data.id');
        $this->decide($this->regionalHead, $id, 'screen')->assertOk();
        $invoice = $this->decide($this->nationalHead, $id, 'moderate')->assertOk()
            ->assertJsonPath('data.status', 'menunggu_bayar')->json('data.invoice.id');

        return [$id, $invoice];
    }

    public function test_a_chapter_is_active_only_after_screening_moderation_and_payment(): void
    {
        $user = $this->applicant();
        $id = $this->applyChapter($user)->assertCreated()->assertJsonPath('data.status', 'screening')->json('data.id');
        $this->decide($this->nationalHead, $id, 'moderate')->assertStatus(409);
        $this->assertNull($this->newChapter());

        $this->decide($this->regionalHead, $id, 'screen')->assertOk()->assertJsonPath('data.status', 'moderasi');
        $this->assertNull($this->newChapter());

        $invoice = $this->decide($this->nationalHead, $id, 'moderate')->assertOk()->json('data.invoice.id');
        $this->assertNull($this->newChapter());
        $this->send($this->nationalHead, "/chapter-registrations/{$id}/approve")->assertStatus(409)->assertJsonPath('code', 'invoice_not_paid');

        $this->settle($user, $invoice, $this->regionalTreasurer);
        $this->assertNull($this->newChapter());
        $this->assertDatabaseHas('ledger_entries', ['amount' => 200_000, 'restricted' => true]);
        $this->decide($this->nationalHead, $id, 'moderate', 'tolak', 'x')->assertStatus(409)->assertJsonPath('code', 'payment_in_progress');

        $this->send($this->nationalHead, "/chapter-registrations/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'disetujui');

        $chapter = $this->newChapter();
        $this->assertSame('aktif', $chapter->status->value);
        $this->assertSame($this->west->id, $chapter->parent_id);
        $profile = $user->fresh()->memberProfile;
        $this->assertSame($chapter->id, $profile->activeMembership->organization_id);
        $this->assertSame('NVI-2026-000001', $profile->member_number);
        $this->assertDatabaseHas('board_assignments', ['organization_id' => $chapter->id, 'member_profile_id' => $profile->id, 'is_head' => true, 'status' => 'aktif']);
        $this->assertSame(0, DB::table('invoices')->where('purpose', 'registrasi_member')->count());
        $this->send($this->nationalHead, "/chapter-registrations/{$id}/approve")->assertStatus(409);
        $this->assertSame(1, Organization::query()->where('name', 'Chapter Baru')->count());
    }

    public function test_without_a_tariff_moderation_finishes_the_registration_and_an_existing_member_moves(): void
    {
        $founder = $this->member($this->chapterEast);
        $east = $this->officer($this->east, 'ketua_regional');
        $id = $this->applyChapter($founder->user, ['regional_id' => $this->east->id])->assertCreated()->json('data.id');
        $this->decide($east, $id, 'screen')->assertOk();

        $this->decide($this->nationalHead, $id, 'moderate')->assertOk()->assertJsonPath('data.status', 'disetujui')->assertJsonPath('data.invoice', null);

        $this->assertSame($this->newChapter()->id, $founder->fresh()->activeMembership->organization_id);
        $this->assertSame(2, DB::table('org_members')->where('member_profile_id', $founder->id)->count());
    }

    public function test_an_officer_elsewhere_cannot_be_the_founding_head(): void
    {
        $officer = $this->officer($this->chapterB, 'bendahara_chapter');

        $this->applyChapter($officer)->assertStatus(422)->assertJsonPath('code', 'not_eligible_head');
    }

    public function test_rejection_needs_a_reason_and_creates_nothing(): void
    {
        $user = $this->applicant();
        $id = $this->applyChapter($user)->json('data.id');

        $this->decide($this->regionalHead, $id, 'screen', 'tolak')->assertStatus(422);
        $this->decide($this->regionalHead, $id, 'screen', 'tolak', 'Belum ada kegiatan.')->assertOk()->assertJsonPath('data.status', 'ditolak');

        $this->assertNull($this->newChapter());
        $this->assertNull($user->fresh()->memberProfile);
        $this->assertSame(0, DB::table('invoices')->count());
    }

    public function test_rejection_after_billing_but_before_money_cancels_the_invoice(): void
    {
        [$id, $invoice] = $this->billed($this->applicant());

        $this->decide($this->nationalHead, $id, 'moderate', 'tolak', 'Data ganda.')->assertOk()->assertJsonPath('data.status', 'ditolak');

        $this->assertSame('batal', Invoice::query()->find($invoice)->status->value);
    }

    public function test_only_the_assigned_regional_and_national_head_may_decide(): void
    {
        $id = $this->applyChapter($this->applicant())->json('data.id');
        $eastHead = $this->officer($this->east, 'ketua_regional');

        $this->fetch($eastHead, "/chapter-registrations/{$id}")->assertNotFound();
        $this->decide($eastHead, $id, 'screen')->assertNotFound();
        $this->decide($this->regionalTreasurer, $id, 'screen')->assertForbidden();
        $this->decide($this->regionalHead, $id, 'screen')->assertOk();
        $this->decide($this->regionalHead, $id, 'moderate')->assertForbidden();
        $this->fetch($eastHead, '/chapter-registrations')->assertOk()->assertJsonCount(0, 'data');
        $this->fetch($this->regionalHead, '/chapter-registrations')->assertOk()->assertJsonCount(1, 'data');
        $this->fetch($this->applicant(), '/chapter-registrations')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_chapter_fee_never_reaches_unauthorised_people(): void
    {
        $user = $this->applicant();
        [$id, $invoice] = $this->billed($user);

        foreach ([$user, $this->regionalHead, $this->regionalTreasurer, $this->nationalHead] as $allowed) {
            $this->fetch($allowed, "/chapter-registrations/{$id}")->assertOk()->assertJsonPath('data.invoice.amount', 200_000);
        }

        $others = [$this->applicant(), $this->member()->user, $this->officer($this->east, 'ketua_regional'),
            $this->officer($this->chapterA, 'bendahara_chapter'), $this->officer($this->chapterA, 'ketua_chapter')];
        foreach ($others as $other) {
            foreach (["/chapter-registrations/{$id}", '/chapter-registrations', '/me/chapter-registrations', "/invoices/{$invoice}", '/me/invoices', '/payments/pending'] as $path) {
                $this->assertStringNotContainsString('200000', $this->fetch($other, $path)->getContent(), $path);
            }
        }
        $this->app['auth']->forgetGuards();
        $this->assertStringNotContainsString('200000', $this->getJson('/api/v1/organizations')->getContent());
        $this->getJson("/api/v1/chapter-registrations/{$id}")->assertUnauthorized();
    }

    public function test_names_are_unique_within_a_regional_and_open_applications(): void
    {
        $this->applyChapter($this->applicant())->assertCreated();

        $this->applyChapter($this->applicant(), ['name' => 'chapter baru'])->assertStatus(409)->assertJsonPath('code', 'chapter_name_taken');
        $this->applyChapter($this->applicant(), ['name' => strtoupper($this->chapterA->name)])->assertStatus(409)->assertJsonPath('code', 'chapter_name_taken');
        $this->applyChapter($this->applicant(), ['regional_id' => $this->chapterA->id, 'name' => 'Lain'])->assertStatus(422)->assertJsonPath('code', 'regional_not_open');
    }

    public function test_the_adart_acceptance_is_recorded_for_a_chapter(): void
    {
        $user = $this->applicant();
        $id = $this->applyChapter($user)->json('data.id');

        $this->assertDatabaseHas('document_acceptances', ['user_id' => $user->id, 'version' => '1', 'context' => 'registrasi_chapter', 'reference_id' => $id]);
    }
}
