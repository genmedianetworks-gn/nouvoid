<?php

namespace Tests\Feature\Finance;

use App\Models\User;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\FeeSchedule;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Governance\GovernanceTestCase;

abstract class FinanceTestCase extends GovernanceTestCase
{
    private int $reference = 0;

    /** Saldo awal kas uji; dikunci database setelah kas dibuat. */
    protected int $openingBalance = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Bukti uji ditulis ke folder sementara, bukan ke storage pengembangan.
        config(['filesystems.disks.local.root' => storage_path('framework/testing/proofs')]);
        Storage::forgetDisk('local');

        foreach ([$this->national, $this->west, $this->east, $this->chapterA, $this->chapterB] as $organization) {
            $this->account($organization);
        }
        $this->tariff($this->chapterA, InvoicePurpose::Renewal, 50_000);
        $this->tariff($this->chapterB, InvoicePurpose::Renewal, 60_000);
        $this->tariff($this->national, InvoicePurpose::Renewal, 15_000);
        $this->tariff($this->west, InvoicePurpose::ChapterAnnualDue, 100_000, ['allows_partial' => true]);
    }

    protected function tearDown(): void
    {
        Storage::disk('local')->deleteDirectory('payment-proofs');
        parent::tearDown();
    }

    protected function account(Organization $organization, string $type = 'umum', ?int $opening = null): FinancialAccount
    {
        return FinancialAccount::query()->create([
            'organization_id' => $organization->id, 'organization_type' => $organization->type->value,
            'name' => "Kas {$type}", 'type' => $type, 'bank_name' => 'Bank Contoh',
            'account_number' => '00000'.$organization->id, 'account_holder' => 'Rekening Contoh',
            'opening_balance' => $opening ?? $this->openingBalance,
        ]);
    }

    protected function tariff(Organization $organization, InvoicePurpose $purpose, int $amount, array $extra = []): FeeSchedule
    {
        return FeeSchedule::query()->create($extra + [
            'organization_id' => $organization->id, 'purpose' => $purpose->value, 'amount' => $amount,
            'period_unit' => 'tahun', 'effective_from' => '2026-01-01',
        ]);
    }

    protected function invoice(MemberProfile|Organization $payer, Organization $recipient, InvoicePurpose $purpose = InvoicePurpose::Renewal, ?string $key = null): Invoice
    {
        $this->reference++;

        return app(IssueInvoice::class)->handle($recipient, $payer, $purpose, 'uji', $this->reference, $key ?? 'kunci-'.$this->reference);
    }

    /** Tagihan iuran chapter A ke regional barat beserta ketuanya. */
    protected function chapterDue(): array
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');

        return [$this->invoice($this->chapterA, $this->west, InvoicePurpose::ChapterAnnualDue), $head];
    }

    /** Gambar PNG asli; $shade membedakan isinya. */
    protected function proof(int $shade = 1): UploadedFile
    {
        $image = imagecreatetruecolor(40, 40);
        imagefill($image, 0, 0, imagecolorallocate($image, $shade % 256, intdiv($shade, 256), 90));
        ob_start();
        imagepng($image);

        return UploadedFile::fake()->createWithContent("bukti-{$shade}.png", (string) ob_get_clean());
    }

    protected function actAs(User $user): void
    {
        Sanctum::actingAs($user);
    }

    protected function pay(User $user, Invoice $invoice, array $data = [], ?UploadedFile $file = null): TestResponse
    {
        $this->actAs($user);

        return $this->post("/api/v1/invoices/{$invoice->id}/payments", $data + [
            'proof' => $file ?? $this->proof($invoice->id),
            'amount' => $invoice->outstanding(),
            'transferred_on' => '2026-12-20',
        ], ['Accept' => 'application/json']);
    }

    protected function verify(User $user, int $payment, array $data = []): TestResponse
    {
        $this->actAs($user);

        return $this->postJson("/api/v1/payments/{$payment}/verify", $data);
    }

    protected function reject(User $user, int $payment, string $reason = 'Nominal tidak cocok dengan mutasi.'): TestResponse
    {
        $this->actAs($user);

        return $this->postJson("/api/v1/payments/{$payment}/reject", ['reason' => $reason]);
    }
}
