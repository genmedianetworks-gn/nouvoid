<?php

namespace App\Modules\Membership\Actions;

use App\Models\User;
use App\Modules\Finance\Actions\CloseInvoice;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Membership\Models\ChapterRegistration;
use App\Modules\Membership\Models\DocumentAcceptance;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\MemberRegistration;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

trait HandlesRegistrations
{
    /** Semua pengajuan seorang user antre di baris akunnya, jadi pemeriksaan "satu saja" tidak bisa disalip. */
    private function lockUser(int $userId): User
    {
        return User::query()->lockForUpdate()->findOrFail($userId);
    }

    private function requireNoOpenRegistration(User $user): void
    {
        $open = MemberRegistration::query()->where('user_id', $user->id)->whereIn('status', MemberRegistration::OPEN)->exists()
            || ChapterRegistration::query()->where('user_id', $user->id)->whereIn('status', ChapterRegistration::OPEN)->exists();

        if ($open) {
            throw new DomainError('registration_open', 'Masih ada pengajuan Anda yang belum selesai.', 409);
        }
    }

    private function requireCurrentAdart(string $version): void
    {
        if ($version !== RuleSetting::string('membership.adart_version')) {
            throw new DomainError('adart_version_outdated', 'Versi AD/ART sudah berganti. Muat ulang lalu setujui versi terbaru.', 409);
        }
    }

    private function acceptAdart(User $user, string $context, int $referenceId): void
    {
        DocumentAcceptance::query()->create([
            'user_id' => $user->id, 'document' => 'ad_art', 'version' => RuleSetting::string('membership.adart_version'),
            'context' => $context, 'reference_id' => $referenceId,
        ]);
    }

    /** Calon ketua pendiri: belum anggota, atau anggota chapter aktif yang tidak sedang menjabat. */
    private function requireEligibleHead(?MemberProfile $profile): void
    {
        if ($profile === null) {
            return;
        }

        $holdsOffice = BoardAssignment::query()->where('member_profile_id', $profile->id)->where('status', 'aktif')
            ->whereHas('term', fn ($q) => $q->where('status', '!=', 'selesai')->where('ends_on', '>=', EffectivePermissions::today()))
            ->exists();

        if ($profile->type->value !== 'anggota_chapter' || $profile->status->value !== 'aktif' || $holdsOffice) {
            throw new DomainError('not_eligible_head', 'Privater, anggota tidak aktif, dan pengurus yang masih menjabat tidak bisa mendirikan chapter.');
        }
    }

    private function newMemberNumber(): string
    {
        return sprintf('NVI-%d-%06d', now('Asia/Jakarta')->year, DB::scalar("select nextval('member_number_seq')"));
    }

    /** Uang yang sudah masuk atau sedang diperiksa menahan penolakan dan pembatalan: belum ada aturan pengembalian. */
    private function releaseInvoice(?int $invoiceId, ?User $actor): void
    {
        if ($invoiceId === null) {
            return;
        }

        $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoiceId);
        if ($invoice->paid_amount > 0 || $invoice->hasPendingPayment()) {
            throw new DomainError('payment_in_progress', 'Sudah ada pembayaran, jadi pengajuan tidak bisa ditolak atau dibatalkan.', 409);
        }
        if ($invoice->status === InvoiceStatus::Issued) {
            app(CloseInvoice::class)->cancel($invoice, $actor);
        }
    }

    private function requirePaid(?int $invoiceId): ?Invoice
    {
        if ($invoiceId === null) {
            return null;
        }

        $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoiceId);
        if ($invoice->status !== InvoiceStatus::Paid) {
            throw new DomainError('invoice_not_paid', 'Pembayaran belum terverifikasi.', 409);
        }

        return $invoice;
    }

    private function requireNotSelf(User $actor, int $applicantId): void
    {
        if ($actor->id === $applicantId) {
            throw new DomainError('self_review', 'Pengajuan sendiri harus diperiksa orang lain.', 403);
        }
    }

    private function requireOpen(MemberRegistration|ChapterRegistration $registration, array $statuses): void
    {
        if (! in_array($registration->status, $statuses, true)) {
            throw new DomainError('registration_not_reviewable', 'Pengajuan ini tidak bisa diproses pada tahap sekarang.', 409);
        }
    }
}
