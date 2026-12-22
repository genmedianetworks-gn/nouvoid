<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentProof;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class PaymentTest extends FinanceTestCase
{
    public function test_full_payment_settles_the_invoice(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');

        $payment = $this->pay($member->user, $invoice)->assertCreated()
            ->assertJsonPath('data.status', 'menunggu_verifikasi')->json('data.id');
        $this->assertSame('terbit', $invoice->fresh()->status->value);

        $this->verify($treasurer, $payment)->assertOk()->assertJsonPath('data.status', 'terverifikasi');

        $invoice->refresh();
        $this->assertSame(['lunas', 50_000], [$invoice->status->value, $invoice->paid_amount]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.verified', 'subject_id' => $payment, 'actor_user_id' => $treasurer->id]);
    }

    public function test_partial_then_rest(): void
    {
        [$invoice, $head] = $this->chapterDue();
        $treasurer = $this->officer($this->west, 'bendahara_regional');

        $first = $this->pay($head, $invoice, ['amount' => 40_000])->assertCreated()->json('data.id');
        $this->verify($treasurer, $first)->assertOk();
        $this->assertSame('sebagian', $invoice->fresh()->status->value);

        $second = $this->pay($head, $invoice->fresh(), [], $this->proof(900))->assertCreated()->json('data.id');
        $this->verify($treasurer, $second)->assertOk();
        $this->assertSame(['lunas', 100_000], [$invoice->fresh()->status->value, $invoice->fresh()->paid_amount]);
    }

    public function test_partial_is_refused_when_tariff_does_not_allow_it(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);

        $this->pay($member->user, $invoice, ['amount' => 49_999])->assertStatus(422)->assertJsonPath('code', 'partial_not_allowed');
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_overpayment_settles_and_records_the_difference(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $payment = $this->pay($member->user, $invoice, ['amount' => 60_000])->assertCreated()->json('data.id');

        $this->verify($treasurer, $payment)->assertOk()->assertJsonPath('data.excess_amount', 10_000);

        $this->assertSame(['lunas', 50_000], [$invoice->fresh()->status->value, $invoice->fresh()->paid_amount]);
    }

    public function test_payment_without_proof_is_refused(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);
        $this->actAs($member->user);

        $this->postJson("/api/v1/invoices/{$invoice->id}/payments", ['amount' => 50_000, 'transferred_on' => '2026-12-20'])
            ->assertStatus(422)->assertJsonValidationErrors('proof');
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_only_real_images_within_the_size_limit_are_accepted(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);

        $fake = UploadedFile::fake()->createWithContent('bukti.jpg', '<?php echo 1;');
        $this->pay($member->user, $invoice, [], $fake)->assertStatus(422)->assertJsonPath('code', 'invalid_proof');

        $huge = UploadedFile::fake()->create('bukti.jpg', 5121, 'image/jpeg');
        $this->pay($member->user, $invoice, [], $huge)->assertStatus(422)->assertJsonValidationErrors('proof');

        $this->assertSame(0, PaymentProof::query()->count());
    }

    public function test_one_proof_serves_only_one_invoice(): void
    {
        $member = $this->member();
        $first = $this->invoice($member, $this->chapterA);
        $second = $this->invoice($member, $this->chapterA);
        $this->pay($member->user, $first, [], $this->proof(7))->assertCreated();

        $this->pay($member->user, $second, [], $this->proof(7))->assertStatus(409)->assertJsonPath('code', 'proof_already_used');

        $this->assertCount(1, Storage::disk('local')->allFiles('payment-proofs'));
    }

    public function test_resending_the_same_file_does_not_duplicate(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);

        $first = $this->pay($member->user, $invoice, [], $this->proof(7))->assertCreated()->json('data.id');
        $this->pay($member->user, $invoice, [], $this->proof(7))->assertOk()->assertJsonPath('data.id', $first);
        $this->pay($member->user, $invoice, [], $this->proof(8))->assertStatus(409)->assertJsonPath('code', 'payment_pending_exists');

        $this->assertSame(1, Payment::query()->count());
    }

    public function test_rejected_payment_changes_nothing_and_can_be_resubmitted(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);
        $other = $this->invoice($member, $this->chapterA);
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $payment = $this->pay($member->user, $invoice, [], $this->proof(7))->assertCreated()->json('data.id');

        $this->actAs($treasurer);
        $this->postJson("/api/v1/payments/{$payment}/reject")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->reject($treasurer, $payment)->assertOk()->assertJsonPath('data.status', 'ditolak');
        $this->assertSame(['terbit', 0], [$invoice->fresh()->status->value, $invoice->fresh()->paid_amount]);

        $this->pay($member->user, $other, [], $this->proof(7))->assertStatus(409)->assertJsonPath('code', 'proof_already_used');
        $this->pay($member->user, $invoice, [], $this->proof(7))->assertCreated();
    }

    public function test_processed_payment_cannot_be_processed_again(): void
    {
        $member = $this->member();
        $invoice = $this->invoice($member, $this->chapterA);
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $payment = $this->pay($member->user, $invoice)->json('data.id');
        $this->verify($treasurer, $payment)->assertOk();

        $this->verify($treasurer, $payment)->assertStatus(409)->assertJsonPath('code', 'payment_already_processed');
        $this->reject($treasurer, $payment)->assertStatus(409)->assertJsonPath('code', 'payment_already_processed');
        $this->assertSame(50_000, $invoice->fresh()->paid_amount);
    }

    public function test_bank_reference_cannot_be_verified_twice(): void
    {
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $one = $this->member();
        $two = $this->member();
        $first = $this->pay($one->user, $this->invoice($one, $this->chapterA), ['bank_reference' => 'trx 001'])->json('data.id');
        $second = $this->pay($two->user, $this->invoice($two, $this->chapterA))->json('data.id');
        $this->verify($treasurer, $first)->assertOk();

        $this->verify($treasurer, $second, ['bank_reference' => 'TRX001'])
            ->assertStatus(409)->assertJsonPath('code', 'bank_reference_used');

        $this->assertSame('menunggu_verifikasi', Payment::query()->find($second)->status->value);
    }
}
