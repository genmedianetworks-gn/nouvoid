<?php

namespace Tests\Feature\Dues;

use App\Models\User;
use App\Modules\Finance\Dues\Actions\EvaluateArrears;
use App\Modules\Finance\Dues\Actions\GenerateDues;
use App\Modules\Finance\Dues\Models\OrgSubscription;
use App\Modules\Finance\Dues\Models\RegionalDue;
use App\Modules\Finance\Dues\Standing;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Membership\Actions\RecordPrivater;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finance\FinanceTestCase;

/**
 * Hari ini 22 Desember 2026. Registrasi ulang chapter Rp100.000 (seragam, jatuh tempo 31 Januari 2027);
 * iuran regional barat Rp300.000 dan timur Rp400.000; privater Rp15.000 per bulan;
 * chapter A mewajibkan iuran anggota Rp50.000, chapter B tidak.
 */
abstract class DuesTestCase extends FinanceTestCase
{
    private int $key = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tariff($this->national, InvoicePurpose::ChapterAnnualDue, 100_000);
        $this->tariff($this->national, InvoicePurpose::RegionalMonthlyDue, 300_000, ['period_unit' => 'bulan', 'subject_organization_id' => $this->west->id]);
        $this->tariff($this->national, InvoicePurpose::RegionalMonthlyDue, 400_000, ['period_unit' => 'bulan', 'subject_organization_id' => $this->east->id]);
        $this->tariff($this->national, InvoicePurpose::MemberRegistration, 15_000, ['period_unit' => 'bulan']);
        $this->tariff($this->chapterA, InvoicePurpose::Renewal, 50_000, ['is_mandatory' => true, 'effective_from' => '2026-02-01']);
    }

    protected function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Jakarta'));
    }

    protected function generate(string $type, ?string $period = null): array
    {
        return app(GenerateDues::class)->handle($type, $period);
    }

    protected function evaluate(): int
    {
        return app(EvaluateArrears::class)->handle();
    }

    protected function subscription(Organization $chapter, int $year = 2027): OrgSubscription
    {
        return OrgSubscription::query()->where('organization_id', $chapter->id)->where('period_year', $year)->sole();
    }

    protected function regionalDue(Organization $regional, string $month = '2026-12'): RegionalDue
    {
        return RegionalDue::query()->where('organization_id', $regional->id)->where('period_month', "{$month}-01")->sole();
    }

    protected function hasVote(Organization $chapter): bool
    {
        return app(Standing::class)->hasVotingRight($chapter->fresh());
    }

    /** Unggah bukti penuh; mengembalikan id payment. */
    protected function upload(User $payer, int $invoice): int
    {
        $this->key++;

        return $this->pay($payer, Invoice::query()->findOrFail($invoice), file: $this->proof(1000 + $this->key))
            ->assertCreated()->json('data.id');
    }

    protected function settle(User $payer, int $invoice, User $treasurer): void
    {
        $this->verify($treasurer, $this->upload($payer, $invoice))->assertOk();
    }

    protected function fetch(User $user, string $path): TestResponse
    {
        // Objek user segar: relasi yang sudah dimuat tidak boleh terbawa antar-permintaan.
        $this->actAs($user->fresh());

        return $this->getJson("/api/v1{$path}");
    }

    protected function send(User $user, string $path, array $data = [], ?string $key = null): TestResponse
    {
        // Objek user segar: relasi yang sudah dimuat tidak boleh terbawa antar-permintaan.
        $this->actAs($user->fresh());
        $this->key++;

        return $this->postJson("/api/v1{$path}", $data, ['Idempotency-Key' => $key ?? "iuran-{$this->key}"]);
    }

    /** Privater aktif yang sudah membayar sampai tanggal itu. */
    protected function privater(string $paidUntil = '2027-01-15'): MemberProfile
    {
        $member = MemberProfile::factory()->create(['type' => 'privater']);
        app(RecordPrivater::class)->handle($member, Carbon::parse('2026-01-01'))->update(['paid_until' => $paidUntil]);

        return $member;
    }

    protected function paidUntil(MemberProfile $member): string
    {
        return $member->activeMembership()->first()->paid_until->toDateString();
    }

    protected function renew(MemberProfile $member, int $periods, ?string $key = null): TestResponse
    {
        return $this->send($member->user, '/me/privater-renewals', ['periods' => $periods], $key);
    }
}
