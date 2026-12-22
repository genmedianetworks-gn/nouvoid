<?php

namespace App\Modules\Membership\Http;

use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Http\GovernanceResource;
use App\Modules\Membership\Models\ChapterRegistration;
use App\Modules\Membership\Models\MemberRegistration;
use App\Modules\Membership\RegistrationAccess;

/** Hanya dipanggil setelah hak melihat lolos. Tombol yang boleh ditekan dihitung server. */
class RegistrationResource
{
    public function __construct(private readonly RegistrationAccess $access) {}

    public function member(MemberRegistration $registration, User $user): array
    {
        $invoice = $registration->invoice;
        $open = $registration->isOpen();
        $own = $registration->user_id === $user->id;
        $decides = $open && ! $own && $this->access->canDecideMember($user, $registration);
        $noMoney = $this->noMoney($invoice);

        return [
            'id' => $registration->id,
            'type' => $registration->type->value,
            'status' => $this->status($registration->status, $invoice),
            'organization' => GovernanceResource::organization($registration->organization),
            'applicant_name' => $registration->full_name,
            'city' => $registration->city,
            'periods' => $registration->periods,
            'submitted_at' => $registration->created_at->setTimezone('Asia/Jakarta')->toIso8601String(),
            'rejection_reason' => $registration->rejection_reason,
            'member_number' => $registration->memberProfile?->member_number,
            'invoice' => $this->invoice($invoice),
            'can_approve' => $decides && ($invoice === null || $invoice->status->value === 'lunas'),
            'can_reject' => $decides && $noMoney,
            'can_cancel' => $open && $own && $noMoney,
        ];
    }

    public function chapter(ChapterRegistration $registration, User $user): array
    {
        $invoice = $registration->invoice;
        $open = $registration->isOpen();
        $own = $registration->user_id === $user->id;
        $status = $registration->status;
        $moderates = $open && ! $own && $this->access->canModerate($user);
        $noMoney = $this->noMoney($invoice);

        return [
            'id' => $registration->id,
            'name' => $registration->name,
            'region' => $registration->region,
            'status' => $this->status($status, $invoice),
            'organization' => GovernanceResource::organization($registration->regional),
            'applicant_name' => $registration->head_full_name,
            'city' => $registration->head_city,
            'mandate_basis' => $registration->mandate_basis,
            'term_ends_on' => $registration->term_ends_on->toDateString(),
            'submitted_at' => $registration->created_at->setTimezone('Asia/Jakarta')->toIso8601String(),
            'rejection_reason' => $registration->rejection_reason,
            'invoice' => $this->invoice($invoice),
            'can_screen' => $status === 'screening' && ! $own && $this->access->canScreen($user, $registration),
            'can_moderate' => $status === 'moderasi' && $moderates,
            'can_approve' => $status === 'menunggu_bayar' && $moderates && $invoice?->status->value === 'lunas',
            'can_reject' => $status === 'menunggu_bayar' && $moderates && $noMoney,
            'can_cancel' => $open && $own && $noMoney,
        ];
    }

    private function noMoney(?Invoice $invoice): bool
    {
        return $invoice === null || ($invoice->paid_amount === 0 && ! $invoice->hasPendingPayment());
    }

    /** `menunggu_verifikasi` tidak disimpan: dibaca dari pembayaran yang sedang menunggu. */
    private function status(string $status, ?Invoice $invoice): string
    {
        return $status === 'menunggu_bayar' && $invoice?->hasPendingPayment() ? 'menunggu_verifikasi' : $status;
    }

    private function invoice(?Invoice $invoice): ?array
    {
        return $invoice === null ? null : [
            'id' => $invoice->id, 'number' => $invoice->number,
            'status' => $invoice->status->value, 'amount' => $invoice->amount,
        ];
    }
}
