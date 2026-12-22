<?php

namespace Tests\Feature\Dues;

use App\Modules\Finance\Dues\Models\MembershipRenewal;
use App\Modules\Finance\Dues\Models\OrgSubscription;
use App\Modules\Finance\Dues\Models\RegionalDue;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Organization\Models\Organization;

class GenerationTest extends DuesTestCase
{
    public function test_chapter_dues_are_generated_once_per_year(): void
    {
        $this->assertSame(3, $this->generate('chapter')['created']);
        $this->assertSame(0, $this->generate('chapter')['created']);

        $this->assertSame(3, OrgSubscription::query()->where('period_year', 2027)->count());
        $this->assertSame(3, Invoice::query()->where('purpose', 'iuran_tahunan_chapter')->count());

        $due = $this->subscription($this->chapterA);
        $this->assertSame($this->west->id, $due->invoice->organization_id);
        $this->assertSame('2027-01-31 23:59:59', $due->due_at->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'));
        $this->assertNull($due->invoice->expires_at);
        $this->assertRejectedByDatabase('org_subscriptions_organization_id_period_year_unique',
            fn () => OrgSubscription::query()->create($due->only(['organization_id', 'period_year', 'fee_schedule_id', 'amount', 'due_at'])));
    }

    public function test_regional_dues_are_generated_once_per_month_with_their_own_tariff(): void
    {
        $this->assertSame(2, $this->generate('regional')['created']);
        $this->assertSame(0, $this->generate('regional')['created']);
        $this->assertSame(300_000, $this->regionalDue($this->west)->amount);
        $this->assertSame(400_000, $this->regionalDue($this->east)->amount);
        $this->assertSame($this->national->id, $this->regionalDue($this->west)->invoice->organization_id);

        $this->at('2027-01-01 00:20:00');
        $this->assertSame(2, $this->generate('regional')['created']);
        $this->assertSame(4, RegionalDue::query()->count());
    }

    public function test_a_period_that_has_not_opened_yet_is_refused(): void
    {
        $this->at('2026-10-31 23:59:59');
        $this->assertSame('2026', $this->generate('chapter')['period']);
        $this->at('2026-11-01 00:00:00');
        $this->assertSame('2027', $this->generate('chapter')['period']);
        $this->expectExceptionMessage('belum waktunya terbit');
        $this->generate('chapter', '2028');
    }

    public function test_new_tariffs_do_not_change_issued_bills_and_missing_data_skips_only_that_payer(): void
    {
        $this->generate('chapter');
        $this->tariff($this->national, InvoicePurpose::ChapterAnnualDue, 900_000, ['effective_from' => '2026-12-22']);
        $this->assertSame(100_000, $this->subscription($this->chapterA)->invoice->amount);

        $north = Organization::factory()->regional($this->national)->create();
        $result = $this->generate('regional');
        $this->assertSame(2, $result['created']);
        $this->assertSame([['organization_id' => $north->id, 'reason' => 'fee_not_set']], $result['skipped']);
        $this->assertDatabaseMissing('regional_dues', ['organization_id' => $north->id]);
    }

    public function test_renewals_only_exist_where_the_chapter_makes_dues_mandatory(): void
    {
        $inA = $this->member($this->chapterA);
        $this->member($this->chapterB);
        // Baru bergabung tahun ini: iurannya mulai tahun depan.
        $new = $this->member($this->chapterA);
        $new->memberships()->first()->update(['joined_at' => '2027-01-02']);

        $this->at('2027-01-05 09:00:00');
        $this->assertSame(1, $this->generate('member')['created']);
        $this->assertSame(0, $this->generate('member')['created']);
        $this->assertSame([$inA->id], MembershipRenewal::query()->pluck('member_profile_id')->all());
    }

    public function test_the_manual_endpoint_is_for_the_central_chair_only(): void
    {
        $chair = $this->officer($this->national, 'ketua_pusat');
        $this->send($this->officer($this->west, 'ketua_regional'), '/dues/generate', ['type' => 'chapter'])->assertForbidden();
        $this->send($this->officer($this->national, 'bendahara_pusat'), '/dues/generate', ['type' => 'chapter'])->assertForbidden();
        $this->send($chair, '/dues/generate', ['type' => 'chapter'])->assertOk()->assertJsonPath('data.created', 3);
        $this->send($chair, '/dues/generate', ['type' => 'chapter'])->assertOk()->assertJsonPath('data.created', 0);
        $this->send($chair, '/dues/generate', ['type' => 'chapter', 'period' => '2027-01'])->assertUnprocessable();
    }

    public function test_the_scheduled_commands_run(): void
    {
        $this->artisan('dues:generate')->assertSuccessful();
        $this->artisan('dues:evaluate')->assertSuccessful();
        $this->assertSame(3, OrgSubscription::query()->count());
    }
}
