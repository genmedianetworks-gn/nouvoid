<?php

namespace Tests\Feature\Finance;

use App\Modules\Finance\Actions\CloseInvoice;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\Invoice;
use App\Support\DomainError;
use Illuminate\Support\Carbon;

class InvoiceTest extends FinanceTestCase
{
    private function assertDomainError(string $code, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Seharusnya ditolak dengan {$code}.");
        } catch (DomainError $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    public function test_issue_copies_tariff_account_and_due_date(): void
    {
        $invoice = $this->invoice($this->member(), $this->chapterA);

        $this->assertSame(50_000, $invoice->amount);
        $this->assertSame('terbit', $invoice->status->value);
        $this->assertSame('00000'.$this->chapterA->id, $invoice->account_number);
        $this->assertStringStartsWith('INV-2026-', $invoice->number);
        $this->assertSame('2027-01-05 23:59:59', $invoice->due_at->setTimezone('Asia/Jakarta')->toDateTimeString());
        $this->assertNull($invoice->expires_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice.issued', 'subject_id' => $invoice->id]);
    }

    public function test_repeating_the_same_key_returns_the_same_invoice(): void
    {
        $member = $this->member();
        $issue = fn () => app(IssueInvoice::class)->handle($this->chapterA, $member, InvoicePurpose::Renewal, 'uji', 1, 'kunci-sama');

        $this->assertSame($issue()->id, $issue()->id);
        $this->assertSame(1, Invoice::query()->count());
    }

    public function test_same_key_with_other_content_is_refused(): void
    {
        $member = $this->member();
        $issue = app(IssueInvoice::class);
        $issue->handle($this->chapterA, $member, InvoicePurpose::Renewal, 'uji', 1, 'kunci-sama');

        $this->assertDomainError('idempotency_key_reused',
            fn () => $issue->handle($this->chapterA, $member, InvoicePurpose::Renewal, 'uji', 2, 'kunci-sama'));
    }

    public function test_one_open_invoice_per_reference(): void
    {
        $member = $this->member();
        $issue = app(IssueInvoice::class);
        $issue->handle($this->chapterA, $member, InvoicePurpose::Renewal, 'uji', 1, 'a');

        $this->assertDomainError('open_invoice_exists',
            fn () => $issue->handle($this->chapterA, $member, InvoicePurpose::Renewal, 'uji', 1, 'b'));
    }

    public function test_parties_must_match_the_purpose(): void
    {
        $issue = app(IssueInvoice::class);

        // Iuran chapter A harus ke regionalnya sendiri, bukan regional lain.
        $this->assertDomainError('invalid_parties',
            fn () => $issue->handle($this->east, $this->chapterA, InvoicePurpose::ChapterAnnualDue, 'uji', 1, 'a'));
        $this->assertDomainError('invalid_parties',
            fn () => $issue->handle($this->west, $this->member(), InvoicePurpose::ChapterAnnualDue, 'uji', 1, 'b'));
        $this->assertDomainError('invalid_parties',
            fn () => $issue->handle($this->west, $this->member(), InvoicePurpose::Renewal, 'uji', 1, 'c'));
    }

    public function test_missing_tariff_or_account_is_refused(): void
    {
        $issue = app(IssueInvoice::class);

        $this->assertDomainError('fee_not_set',
            fn () => $issue->handle($this->chapterA, $this->member(), InvoicePurpose::MemberRegistration, 'uji', 1, 'a'));
        $this->assertDomainError('account_not_set',
            fn () => $issue->handle($this->chapterEast, $this->member($this->chapterEast), InvoicePurpose::Renewal, 'uji', 2, 'b', 1000));
    }

    public function test_newer_tariff_applies_only_to_new_invoices(): void
    {
        $old = $this->invoice($this->member(), $this->chapterA);
        $this->tariff($this->chapterA, InvoicePurpose::Renewal, 75_000, ['effective_from' => '2026-12-01']);
        $this->tariff($this->chapterA, InvoicePurpose::Renewal, 90_000, ['effective_from' => '2027-01-01']);

        $this->assertSame(75_000, $this->invoice($this->member(), $this->chapterA)->amount);
        $this->assertSame(50_000, $old->fresh()->amount);
    }

    public function test_only_invoices_marked_to_expire_do_so_and_pending_proof_holds_them(): void
    {
        $this->tariff($this->chapterA, InvoicePurpose::MemberRegistration, 20_000, ['expires_unpaid' => true, 'due_days' => 3]);
        $member = $this->member();
        $waiting = $this->invoice($member, $this->chapterA, InvoicePurpose::MemberRegistration);
        $silent = $this->invoice($this->member(), $this->chapterA, InvoicePurpose::MemberRegistration);
        $dues = $this->invoice($this->member(), $this->chapterA);
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $payment = $this->pay($member->user, $waiting, ['transferred_on' => '2026-12-22'])->assertCreated()->json('data.id');

        Carbon::setTestNow('2027-02-01 10:00:00 Asia/Jakarta');

        $this->assertSame(1, app(CloseInvoice::class)->expireOverdue());
        $this->assertSame('kedaluwarsa', $silent->fresh()->status->value);
        $this->assertSame('terbit', $dues->fresh()->status->value);

        // Dibayar tepat waktu, diverifikasi terlambat: tetap sah.
        $this->verify($treasurer, $payment)->assertOk();
        $this->assertSame('lunas', $waiting->fresh()->status->value);
    }

    public function test_cancel_is_refused_once_money_or_proof_exists(): void
    {
        $member = $this->member();
        $open = $this->invoice($this->member(), $this->chapterA);
        $waiting = $this->invoice($member, $this->chapterA);
        $this->pay($member->user, $waiting)->assertCreated();

        $this->assertSame('batal', app(CloseInvoice::class)->cancel($open)->status->value);
        $this->assertDomainError('invoice_not_cancellable', fn () => app(CloseInvoice::class)->cancel($waiting));
    }
}
