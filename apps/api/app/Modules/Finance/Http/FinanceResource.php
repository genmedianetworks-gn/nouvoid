<?php

namespace App\Modules\Finance\Http;

use App\Models\User;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Finance\InvoiceAccess;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Governance\Http\GovernanceResource;

/** Satu bentuk jawaban. Path berkas tidak pernah ikut. */
class FinanceResource
{
    public function __construct(private readonly InvoiceAccess $access) {}

    public function invoice(Invoice $invoice, User $user): array
    {
        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'purpose' => $invoice->purpose->value,
            'status' => $invoice->status->value,
            'amount' => $invoice->amount,
            'paid_amount' => $invoice->paid_amount,
            'outstanding' => $invoice->status->isOpen() ? $invoice->outstanding() : 0,
            'allows_partial' => $invoice->allows_partial,
            'due_at' => $invoice->due_at->setTimezone('Asia/Jakarta')->toIso8601String(),
            'organization' => GovernanceResource::organization($invoice->organization),
            'payer_name' => $invoice->payerOrganization?->name ?? $invoice->payerMember?->full_name
                ?? $invoice->payerUser?->name ?? Sponsorship::query()->whereKey($invoice->reference_id)->value('sponsor_name'),
            'has_pending_payment' => $invoice->hasPendingPayment(),
            'can_pay' => $invoice->isPayable() && ! $invoice->hasPendingPayment() && ($this->access->isPayer($user, $invoice) || $this->access->represents($user, $invoice)),
        ];
    }

    /** Detail menambah rekening tujuan dan riwayat pembayaran. */
    public function detail(Invoice $invoice, User $user): array
    {
        return $this->invoice($invoice, $user) + [
            'account' => [
                'bank_name' => $invoice->bank_name,
                'account_number' => $invoice->account_number,
                'account_holder' => $invoice->account_holder,
            ],
            'payments' => $invoice->payments->map(fn (Payment $payment) => $this->payment($payment->setRelation('invoice', $invoice), $user))->all(),
        ];
    }

    public function payment(Payment $payment, User $user): array
    {
        return [
            'id' => $payment->id,
            'amount' => $payment->amount,
            'excess_amount' => $payment->excess_amount,
            'status' => $payment->status->value,
            'transferred_on' => $payment->transferred_on->toDateString(),
            'bank_reference' => $payment->bank_reference,
            'rejection_reason' => $payment->rejection_reason,
            'submitted_at' => $payment->created_at->setTimezone('Asia/Jakarta')->toIso8601String(),
            'verified_at' => $payment->verified_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
            'can_verify' => $payment->status->value === 'menunggu_verifikasi'
                && $payment->submitted_by !== $user->id
                && $this->access->isVerifier($user, $payment->invoice)
                && ! $this->access->isPayer($user, $payment->invoice),
        ];
    }
}
