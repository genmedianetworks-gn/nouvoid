<?php

namespace Tests\Feature\Membership;

use App\Models\User;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finance\FinanceTestCase;

/** Chapter A berbiaya, chapter B gratis; privater Rp15.000 per bulan; chapter baru Rp200.000. */
abstract class RegistrationTestCase extends FinanceTestCase
{
    private int $key = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Sequence tidak ikut digulung balik antar-test.
        DB::statement('alter sequence member_number_seq restart');
        $this->tariff($this->chapterA, InvoicePurpose::MemberRegistration, 25_000);
        $this->tariff($this->national, InvoicePurpose::MemberRegistration, 15_000, ['period_unit' => 'bulan']);
        $this->tariff($this->west, InvoicePurpose::ChapterRegistration, 200_000);
    }

    protected function applicant(): User
    {
        return User::factory()->create();
    }

    protected function send(User $user, string $path, array $data = [], ?string $key = null): TestResponse
    {
        $this->actAs($user);
        $this->key++;

        return $this->postJson("/api/v1{$path}", $data, ['Idempotency-Key' => $key ?? "daftar-{$this->key}"]);
    }

    protected function fetch(User $user, string $path): TestResponse
    {
        $this->actAs($user);

        return $this->getJson("/api/v1{$path}");
    }

    protected function memberForm(?Organization $chapter, array $extra = []): array
    {
        return $extra + ($chapter
            ? ['type' => 'anggota_chapter', 'chapter_id' => $chapter->id]
            : ['type' => 'privater', 'periods' => 1])
            + ['full_name' => 'Pendaftar Contoh', 'city' => 'Kota Contoh', 'adart_version' => '1', 'adart_accepted' => true];
    }

    protected function applyMember(User $user, ?Organization $chapter, array $extra = [], ?string $key = null): TestResponse
    {
        return $this->send($user, '/me/member-registrations', $this->memberForm($chapter, $extra), $key);
    }

    protected function chapterForm(array $extra = []): array
    {
        return $extra + [
            'regional_id' => $this->west->id, 'name' => 'Chapter Baru', 'region' => 'Kota Baru',
            'full_name' => 'Calon Ketua', 'city' => 'Kota Baru', 'mandate_basis' => 'Musyawarah pendiri.',
            'term_ends_on' => '2028-12-31', 'adart_version' => '1', 'adart_accepted' => true,
        ];
    }

    protected function applyChapter(User $user, array $extra = [], ?string $key = null): TestResponse
    {
        return $this->send($user, '/me/chapter-registrations', $this->chapterForm($extra), $key);
    }

    /** Unggah bukti oleh pendaftar lalu verifikasi oleh bendahara penerima. */
    protected function settle(User $payer, int $invoice, User $treasurer): void
    {
        $payment = $this->pay($payer, Invoice::query()->findOrFail($invoice))->assertCreated()->json('data.id');
        $this->verify($treasurer, $payment)->assertOk();
    }
}
