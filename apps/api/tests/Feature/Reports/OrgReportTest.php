<?php

namespace Tests\Feature\Reports;

use App\Models\User;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Ledger;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Finance\CashTestCase;

class OrgReportTest extends CashTestCase
{
    private const PERIOD = ['period_start' => '2026-12-01', 'period_end' => '2026-12-22'];

    private function draft(User $user, Organization $organization, string $kind = 'keuangan', array $data = [])
    {
        return $this->post_($user, "/organizations/{$organization->id}/org-reports", $data + ['kind' => $kind] + self::PERIOD);
    }

    private function published(User $user, Organization $organization, string $kind = 'keuangan', array $data = []): int
    {
        $id = $this->draft($user, $organization, $kind, $data)->assertCreated()->json('data.id');
        $this->post_($user, "/org-reports/{$id}/publish")->assertOk();

        return $id;
    }

    private function guest(string $path)
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson("/api/v1{$path}");
    }

    private function settle(User $payer, User $treasurer, $invoice): void
    {
        $payment = $this->pay($payer, $invoice)->assertCreated()->json('data.id');
        $this->verify($treasurer, $payment)->assertOk();
    }

    public function test_money_from_chapters_is_one_line_in_the_regional_report(): void
    {
        $treasurer = $this->officer($this->west, 'bendahara_regional');
        foreach ([$this->chapterA, $this->chapterB] as $chapter) {
            $head = $this->officer($chapter, 'ketua_chapter');
            $this->settle($head, $treasurer, $this->invoice($chapter, $this->west, InvoicePurpose::ChapterAnnualDue));
        }

        $id = $this->published($treasurer, $this->west);
        $response = $this->guest("/org-reports/{$id}")->assertOk();

        $this->assertSame([['label' => 'Pemasukan dari chapter', 'amount' => 200_000]], $response->json('data.content.income_lines'));
        foreach ([$this->chapterA, $this->chapterB] as $chapter) {
            $this->assertStringNotContainsString($chapter->name, $response->getContent());
        }
        $totals = app(Ledger::class)->summary([$this->west->id]);
        $response->assertJsonPath('data.content.summary.income', $totals['income'])
            ->assertJsonPath('data.content.summary.balance', $totals['balance'])
            ->assertJsonPath('data.summary.income', 200_000);
    }

    public function test_regional_dues_stay_itemised_in_the_national_report(): void
    {
        $this->tariff($this->national, InvoicePurpose::RegionalMonthlyDue, 250_000);
        $head = $this->officer($this->west, 'ketua_regional');
        $treasurer = $this->officer($this->national, 'bendahara_pusat');
        $this->settle($head, $treasurer, $this->invoice($this->west, $this->national, InvoicePurpose::RegionalMonthlyDue));

        $id = $this->published($treasurer, $this->national);

        $this->guest("/org-reports/{$id}")->assertOk()
            ->assertJsonPath('data.content.income_lines.0', ['label' => "Iuran bulanan {$this->west->name}", 'amount' => 250_000]);
    }

    public function test_expenses_come_from_the_ledger_and_are_flagged_without_proof(): void
    {
        $this->account($this->chapterA, 'merchandise', 500_000);
        [, $treasurer] = $this->board($this->chapterA, 2);
        $this->submit($treasurer, $this->chapterA, 75_000, [
            'account_id' => $this->cash($this->chapterA, 'merchandise')->id, 'purpose' => 'produksi_merchandise', 'category' => 'sablon',
        ])->assertCreated();

        $id = $this->published($treasurer, $this->chapterA);
        $response = $this->guest("/org-reports/{$id}")->assertOk()
            ->assertJsonPath('data.content.expenses.0.has_receipt', false)
            ->assertJsonPath('data.content.expenses.0.recipient', 'P. C.')
            ->assertJsonPath('data.content.expenses.0.purpose', 'produksi_merchandise')
            ->assertJsonPath('data.content.merchandise.profit', -75_000)
            ->assertJsonPath('data.content.merchandise.expense', 75_000)
            ->assertJsonPath('data.content.summary.balance', $this->openingBalance + 425_000);
        $this->assertStringNotContainsString('Penyedia Contoh', $response->getContent());
    }

    public function test_a_published_report_is_frozen_and_changes_become_a_new_version(): void
    {
        $this->openingBalance = 100_000;
        $this->account($this->chapterA, 'event');
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $id = $this->published($treasurer, $this->chapterA, data: ['narrative' => 'Catatan awal.']);

        $this->actAs($treasurer);
        $this->patchJson("/api/v1/org-reports/{$id}", ['narrative' => 'Diubah.'])->assertStatus(409)->assertJsonPath('code', 'report_published');
        $this->post_($treasurer, "/org-reports/{$id}/publish")->assertStatus(409);
        $this->assertThrows(fn () => DB::transaction(fn () => DB::table('org_reports')->where('id', $id)->update(['balance' => 1])), QueryException::class);

        $this->submit($treasurer, $this->chapterA, 40_000, [
            'account_id' => $this->cash($this->chapterA, 'event')->id, 'purpose' => 'event',
        ])->assertCreated();
        $this->get_($treasurer, "/org-reports/{$id}")->assertJsonPath('data.content.summary.expense', 0);

        $this->draft($treasurer, $this->chapterA)->assertStatus(422)->assertJsonPath('code', 'revision_reason_required');
        $next = $this->draft($treasurer, $this->chapterA, data: ['revision_reason' => 'Ada pengeluaran susulan.'])
            ->assertCreated()->assertJsonPath('data.version', 2)->json('data.id');
        // Draf revisi belum terlihat publik.
        $this->guest("/org-reports/{$next}")->assertNotFound();
        $this->post_($treasurer, "/org-reports/{$next}/publish")->assertOk();

        $this->assertSame([2, 1], array_column($this->guest("/org-reports/{$id}/versions")->json('data'), 'version'));
        $this->assertSame([$next], array_column($this->guest('/org-reports?kind=keuangan')->json('data'), 'id'));
        $this->guest("/org-reports/{$id}")->assertJsonPath('data.narrative', 'Catatan awal.');
    }

    public function test_chapter_activity_and_board_reports_stay_inside_the_chapter_and_the_centre(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $own = $this->member($this->chapterA)->user;
        $other = $this->member($this->chapterB)->user;
        $central = $this->officer($this->national, 'ketua_pusat');

        foreach (['kegiatan', 'kepengurusan'] as $kind) {
            $id = $this->published($head, $this->chapterA, $kind);
            foreach ([$own, $central, $head] as $user) {
                $this->get_($user, "/org-reports/{$id}")->assertOk();
            }
            foreach ([$other, User::factory()->create()] as $user) {
                $this->get_($user, "/org-reports/{$id}")->assertNotFound();
                $this->get_($user, "/org-reports/{$id}/versions")->assertNotFound();
                $this->assertSame([], $this->get_($user, "/org-reports?kind={$kind}")->json('data'));
            }
            $this->guest("/org-reports/{$id}")->assertNotFound();
        }
    }

    public function test_regional_activity_reports_are_for_members_not_guests(): void
    {
        $head = $this->officer($this->west, 'ketua_regional');
        $id = $this->published($head, $this->west, 'kepengurusan');

        $this->guest("/org-reports/{$id}")->assertNotFound();
        $this->get_(User::factory()->create(), "/org-reports/{$id}")->assertNotFound();
        $this->get_($this->member($this->chapterEast)->user, "/org-reports/{$id}")->assertOk()
            ->assertJsonPath('data.content.board.0.name', $head->memberProfile->full_name);
    }

    public function test_only_the_right_officer_composes_each_kind(): void
    {
        [$head, $treasurer] = $this->board($this->chapterA, 2);

        $this->draft($head, $this->chapterA)->assertForbidden();
        $this->draft($treasurer, $this->chapterA, 'kegiatan')->assertForbidden();
        $this->draft($treasurer, $this->chapterB)->assertForbidden();
        $this->draft(User::factory()->create(), $this->chapterA)->assertForbidden();
        $this->draft($treasurer, $this->chapterA, data: ['period_end' => '2027-01-01'])->assertStatus(422);
    }

    public function test_organization_reports_never_travel_through_the_event_report_routes(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $id = $this->published($head, $this->chapterA, 'kegiatan');

        $this->guest("/event-reports/{$id}")->assertNotFound();
        $this->assertSame([], $this->guest('/event-reports')->assertOk()->json('data'));
        $this->post_($head, "/reports/event/{$id}/publish")->assertNotFound();
    }
}
