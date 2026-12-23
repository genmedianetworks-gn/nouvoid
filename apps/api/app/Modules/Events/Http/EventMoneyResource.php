<?php

namespace App\Modules\Events\Http;

use App\Models\User;
use App\Modules\Events\Actions\Tickets;
use App\Modules\Events\CheckinCode;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventPaidRequest;
use App\Modules\Events\Models\EventRefund;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Events\Models\SponsorshipPublicProof;
use App\Modules\Events\Models\SponsorshipTier;
use App\Modules\Events\Models\TicketType;
use App\Modules\Events\SponsorshipAccess;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Http\GovernanceResource;

/** Bentuk jawaban sponsor dan tiket. Tombol dihitung server. */
class EventMoneyResource
{
    public function __construct(
        private readonly SponsorshipAccess $access,
        private readonly EventAccess $events,
        private readonly EventResource $event,
        private readonly CheckinCode $code,
        private readonly Tickets $tickets,
    ) {}

    public function tier(SponsorshipTier $tier): array
    {
        return [
            'id' => $tier->id, 'name' => $tier->name, 'min_amount' => $tier->min_amount, 'benefits' => $tier->benefits,
            'quota' => $tier->quota, 'remaining' => $tier->quota - $tier->slots_taken,
        ];
    }

    public function sponsorship(Sponsorship $s, User $user): array
    {
        $event = $s->event;
        $invoice = $this->invoiceOf(InvoicePurpose::Sponsorship, $s->id);
        $record = $this->access->canRecord($user, $event);
        $manage = $this->events->canManage($user, $event);
        $edit = $this->events->canEdit($user, $event);
        $cash = $this->events->canHandleCash($user, $event);
        $documents = $this->access->canViewAgreement($user, $s);

        return [
            'id' => $s->id,
            'event' => $this->event->summary($event),
            'tier' => ['id' => $s->tier->id, 'name' => $s->tier->name, 'min_amount' => $s->tier->min_amount],
            'sponsor_name' => $s->sponsor_name,
            'sponsor_email' => $this->access->canListAll($user, $event) ? $s->sponsor_email : null,
            'partner_id' => $s->partner_id,
            'has_account' => $s->sponsor_user_id !== null,
            'kind' => $s->kind,
            'committed_amount' => $s->committed_amount,
            'received_amount' => $s->received_amount,
            'status' => $s->status,
            'surplus_transfer_allowed' => $s->surplus_transfer_allowed,
            'cancel_reason' => $s->cancel_reason,
            'report_notified_at' => EventResource::time($s->report_notified_at),
            'invoice' => $invoice ? [
                'id' => $invoice->id, 'number' => $invoice->number, 'status' => $invoice->status->value,
                'amount' => $invoice->amount, 'paid_amount' => $invoice->paid_amount,
            ] : null,
            'receipts' => $s->receipts->map(fn ($r) => [
                'id' => $r->id, 'value' => $r->value, 'description' => $r->description,
                'received_on' => $r->received_on->toDateString(), 'has_photo' => $r->path !== null,
            ])->all(),
            'deliverables' => $s->deliverables->map(fn ($d) => [
                'id' => $d->id, 'description' => $d->description, 'status' => $d->status, 'note' => $d->note,
                'decided_at' => EventResource::time($d->decided_at), 'has_proof' => $d->path !== null,
                'can_decide' => $edit && $s->status !== 'batal',
            ])->all(),
            'agreements' => $documents ? $s->agreements->map(fn ($a) => [
                'id' => $a->id, 'uploaded_at' => EventResource::time($a->created_at),
            ])->all() : [],
            'can_agree' => $manage && $s->status === 'penawaran' && $s->recorded_by !== $user->id,
            'can_cancel' => $manage && $s->status !== 'batal',
            'can_invoice' => $cash && $s->kind === 'dana' && $s->status === 'disepakati',
            'can_receive' => ($cash || $edit) && $s->kind === 'barang_jasa' && in_array($s->status, ['disepakati', 'diterima_sebagian'], true),
            'can_upload_agreement' => $record && $s->status !== 'batal',
            'can_link' => $this->access->canLink($user, $event),
            'can_notify' => $record,
            // Pembayaran terverifikasi yang belum punya salinan tersamar untuk laporan publik.
            'public_proof_payments' => $cash && $invoice ? $invoice->payments()->where('status', 'terverifikasi')
                ->whereNotIn('id', SponsorshipPublicProof::query()->where('sponsorship_id', $s->id)->select('payment_id'))
                ->reorder('id')->get()->map(fn ($p) => ['id' => $p->id, 'amount' => $p->amount])->all() : [],
        ];
    }

    public function request(EventPaidRequest $request, User $user): array
    {
        $event = $request->event;

        return [
            'id' => $request->id,
            'event' => $this->event->summary($event),
            'reason' => $request->reason,
            'ticket_plan' => $request->ticket_plan,
            'status' => $request->status,
            'decision_note' => $request->decision_note,
            'decided_at' => EventResource::time($request->decided_at),
            'can_decide' => $request->status === 'diajukan' && $request->requested_by !== $user->id
                && $this->access->canApprovePaid($user, $event),
            'can_withdraw' => $request->status === 'diajukan' && $this->events->canEdit($user, $event),
        ];
    }

    public function type(Event $event, TicketType $type, bool $manage): array
    {
        $data = [
            'id' => $type->id, 'name' => $type->name, 'price' => $type->price, 'quota' => $type->quota,
            'remaining' => $type->quota - $type->seats_taken, 'payment_hours' => $type->payment_hours,
            'sales_start_at' => EventResource::time($type->sales_start_at), 'sales_end_at' => EventResource::time($type->sales_end_at),
            'status' => $type->status, 'on_sale' => $this->tickets->onSale($event, $type),
        ];

        return $manage ? $data + ['sold' => EventRegistration::query()->where('ticket_type_id', $type->id)
            ->whereIn('status', ['lunas', 'hadir'])->count()] : $data;
    }

    /** Untuk pembeli: QR hanya setelah lunas. */
    public function ticket(EventRegistration $ticket): array
    {
        $invoice = $ticket->invoice;
        $open = $ticket->status === 'menunggu_bayar';

        return [
            'id' => $ticket->id,
            'event' => $this->event->summary($ticket->event),
            'type' => $ticket->ticketType->name,
            'attendee_name' => $ticket->guest_name ?? $ticket->display_name,
            'price' => $ticket->price,
            'status' => $ticket->status,
            'pay_before' => EventResource::time($ticket->hold_expires_at),
            'checked_in_at' => EventResource::time($ticket->checked_in_at),
            'qr' => in_array($ticket->status, ['lunas', 'hadir'], true) ? $this->code->qr($ticket) : null,
            'invoice' => [
                'id' => $invoice->id, 'number' => $invoice->number, 'status' => $invoice->status->value,
                'payment_pending' => $invoice->hasPendingPayment(),
                'rejection_reason' => $invoice->payments()->reorder('id', 'desc')->value('rejection_reason'),
            ],
            'refund_policy' => Tickets::REFUND_POLICY,
            'can_cancel' => in_array($ticket->status, ['menunggu_bayar', 'lunas'], true) && ! ($open && $invoice->hasPendingPayment())
                && in_array($ticket->event->status, Event::OPEN, true),
            'can_pay' => $open && $invoice->isPayable() && ! $invoice->hasPendingPayment(),
            'can_send_late_payment' => $ticket->status === 'batal' && ! $invoice->status->isOpen()
                && ! $invoice->payments()->whereIn('status', ['menunggu_verifikasi', 'terverifikasi'])->exists(),
        ];
    }

    public function refund(EventRefund $refund, User $user): array
    {
        $registration = $refund->registration;

        return [
            'id' => $refund->id,
            'kind' => $refund->registration_id ? 'tiket' : 'sponsor',
            'name' => $registration ? ($registration->guest_name ?? $registration->display_name) : $refund->sponsorship->sponsor_name,
            'amount' => $refund->amount,
            'cause' => $refund->cause,
            'status' => $refund->status,
            'bank_reference' => $refund->bank_reference,
            'refunded_on' => $refund->refunded_on?->toDateString(),
            'note' => $refund->note,
            'can_record' => $refund->status === 'menunggu' && $this->access->canRefund($user, $refund->event),
            'can_reduce' => $refund->sponsorship_id !== null,
        ];
    }

    public function organization(Event $event): array
    {
        return GovernanceResource::organization($event->organization);
    }

    private function invoiceOf(InvoicePurpose $purpose, int $referenceId): ?Invoice
    {
        return Invoice::query()->where('purpose', $purpose)->where('reference_id', $referenceId)->orderByDesc('id')->first();
    }
}
