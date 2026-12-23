<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventPaidRequest;
use App\Modules\Events\Models\EventRefund;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Events\Models\SponsorshipTier;
use App\Modules\Events\Models\TicketType;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Governance\Models\AuditLog;

/**
 * Sambungan uang event dengan invoice dan payment: apa yang terjadi pada tiket dan sponsorship
 * saat pembayaran diverifikasi, ditolak, atau objeknya dibatalkan.
 * Urutan kunci selalu invoice, lalu tiket atau sponsorship, lalu event, lalu jenis tiket atau tingkat.
 */
class EventMoney
{
    public function __construct(private readonly Packages $packages) {}

    /** Pembayaran tiket yang tagihannya sudah ditutup: uangnya tetap dicatat lalu dikembalikan. */
    public function acceptsLate(Invoice $invoice): bool
    {
        return $invoice->purpose === InvoicePurpose::Ticket
            && EventRegistration::query()->whereKey($invoice->reference_id)->value('status') === 'batal';
    }

    /**
     * Entri buku kas untuk satu pembayaran: kategori, jumlah, dan sambungan event.
     * Pembayaran paket dipecah menjadi pemasukan tiket dan merchandise.
     *
     * @return list<array<string, mixed>>
     */
    public function ledgerParts(Invoice $invoice, Payment $payment): array
    {
        $whole = ['category' => $invoice->purpose->value, 'amount' => $payment->amount];
        if ($invoice->purpose === InvoicePurpose::Sponsorship) {
            return [['sponsorship_id' => $invoice->reference_id, 'category' => 'sponsor'] + $whole];
        }
        if ($invoice->purpose !== InvoicePurpose::Ticket) {
            return [$whole];
        }
        $ticket = EventRegistration::query()->findOrFail($invoice->reference_id);
        $part = ['registration_id' => $ticket->id] + $whole;
        // Barang yang sudah dilepas tidak terjual: seluruh uang dicatat sebagai tiket lalu dikembalikan.
        if ($ticket->goods_stock !== 'ditahan') {
            return [$part];
        }
        $goods = $ticket->goods_amount + $ticket->shipping_fee;

        return [
            ['amount' => $payment->amount - $goods] + $part,
            ['amount' => $goods, 'category' => 'merchandise'] + $part,
        ];
    }

    /** Panggil di dalam transaksi verifikasi, dengan invoice dan payment terkunci. */
    public function verified(Invoice $invoice, Payment $payment, User $verifier): void
    {
        if ($invoice->purpose === InvoicePurpose::Ticket) {
            $this->ticketPaid($invoice, $payment, $verifier);
        }
        if ($invoice->purpose === InvoicePurpose::Sponsorship) {
            $this->sponsorPaid($invoice, $payment, $verifier);
        }
    }

    public function rejected(Invoice $invoice): void
    {
        if (! $invoice->purpose->isEventMoney() || ! $invoice->status->isOpen()) {
            return;
        }
        if ($invoice->purpose === InvoicePurpose::Ticket) {
            $registration = EventRegistration::query()->lockForUpdate()->findOrFail($invoice->reference_id);
            if ($registration->status === 'batal') {
                $this->closeInvoice($invoice, InvoiceStatus::Cancelled, null);
                $this->packages->release($registration);
            } elseif ($registration->status === 'menunggu_bayar' && $registration->hold_expires_at->isPast()) {
                $this->closeInvoice($invoice, InvoiceStatus::Expired, null);
                $this->releaseSeat($registration, null);
            }
        } elseif (Sponsorship::query()->whereKey($invoice->reference_id)->value('status') === 'batal') {
            $this->closeInvoice($invoice, InvoiceStatus::Cancelled, null);
        }
    }

    public function closeInvoice(Invoice $invoice, InvoiceStatus $status, ?User $actor): void
    {
        $before = $invoice->attributesToArray();
        $invoice->update(['status' => $status]);
        AuditLog::record($actor, $status === InvoiceStatus::Expired ? 'invoice.expired' : 'invoice.cancelled', $invoice, $invoice->organization_id, $before);
    }

    /** Membatalkan tiket dan mengembalikan kursinya ke kuota event dan jenis tiket. */
    public function releaseSeat(EventRegistration $registration, ?User $actor): void
    {
        $event = Event::query()->lockForUpdate()->findOrFail($registration->event_id);
        $type = TicketType::query()->lockForUpdate()->findOrFail($registration->ticket_type_id);
        $before = $registration->attributesToArray();
        $registration->update(['status' => 'batal', 'cancelled_at' => now()]);
        $event->decrement('seats_taken');
        $type->decrement('seats_taken');
        $this->packages->release($registration);
        AuditLog::record($actor, 'ticket.cancelled', $registration, $event->organization_id, $before);
    }

    /** Membuat kewajiban pengembalian untuk satu pembayaran; aman dipanggil dua kali. */
    public function oweRefund(Payment $payment, Event $event, string $cause, User $actor, array $subject): void
    {
        if (EventRefund::query()->where('payment_id', $payment->id)->exists()) {
            return;
        }
        // Barang paket yang sudah terjual tetap hak peserta; hanya bagian tiket yang kembali.
        $ticket = isset($subject['registration_id']) ? EventRegistration::query()->find($subject['registration_id']) : null;
        $amount = $ticket?->goods_stock === 'terjual' ? min($payment->amount, $ticket->ticket_amount) : $payment->amount;
        $refund = EventRefund::query()->create($subject + [
            'event_id' => $event->id, 'organization_id' => $event->organization_id, 'payment_id' => $payment->id,
            'amount' => $amount, 'cause' => $cause, 'status' => 'menunggu', 'created_by' => $actor->id,
        ]);
        AuditLog::record($actor, 'event_refund.opened', $refund, $event->organization_id);
    }

    /**
     * Membatalkan sponsorship. Panggil di dalam transaksi dengan invoice-invoicenya sudah terkunci.
     * Uang yang sudah masuk menjadi kewajiban pengembalian, entri lama tidak diubah.
     */
    public function cancelSponsorship(User $actor, Sponsorship $sponsorship, string $reason, string $cause): void
    {
        $sponsorship = Sponsorship::query()->lockForUpdate()->findOrFail($sponsorship->id);
        if ($sponsorship->status === 'batal') {
            return;
        }
        $event = $sponsorship->event;
        if ($sponsorship->approved_at !== null) {
            SponsorshipTier::query()->lockForUpdate()->findOrFail($sponsorship->tier_id)->decrement('slots_taken');
        }
        foreach ($this->sponsorshipInvoices($sponsorship->id) as $invoice) {
            foreach ($invoice->payments()->where('status', PaymentStatus::Verified)->get() as $payment) {
                $this->oweRefund($payment, $event, $cause, $actor, ['sponsorship_id' => $sponsorship->id]);
            }
            // Bukti yang masih menunggu menahan tagihan sampai diperiksa.
            if ($invoice->status->isOpen() && ! $invoice->hasPendingPayment()) {
                $this->closeInvoice($invoice, InvoiceStatus::Cancelled, $actor);
            }
        }
        $before = $sponsorship->attributesToArray();
        $sponsorship->update(['status' => 'batal', 'cancel_reason' => $reason]);
        AuditLog::record($actor, 'sponsorship.cancelled', $sponsorship, $event->organization_id, $before);
    }

    /** @return iterable<Invoice> */
    public function sponsorshipInvoices(int $sponsorshipId): iterable
    {
        return Invoice::query()->where('purpose', InvoicePurpose::Sponsorship)->where('reference_id', $sponsorshipId)->orderBy('id')->get();
    }

    /** Dikunci sebelum baris event saat event dibatalkan, agar urutan kunci sama dengan verifikasi. */
    public function lockInvoices(int $eventId): void
    {
        $account = Event::query()->findOrFail($eventId)->cash()->value('id');
        if ($account !== null) {
            Invoice::query()->where('financial_account_id', $account)->orderBy('id')->lockForUpdate()->pluck('id');
        }
    }

    /**
     * Dipanggil EventLifecycle saat event dibatalkan penyelenggara, sebelum status pendaftaran diubah.
     * Semua tiket lunas dikembalikan penuh; tiket yang dibatalkan peserta sendiri tidak.
     */
    public function cancelEvent(User $actor, Event $event, string $reason): void
    {
        $tickets = EventRegistration::query()->where('event_id', $event->id)->whereNotNull('ticket_type_id')
            ->whereIn('status', ['menunggu_bayar', 'lunas', 'hadir'])->orderBy('id')->lockForUpdate()->get();
        foreach ($tickets as $ticket) {
            $invoice = Invoice::query()->findOrFail($ticket->invoice_id);
            if ($ticket->status === 'menunggu_bayar') {
                if ($invoice->status->isOpen() && ! $invoice->hasPendingPayment()) {
                    $this->closeInvoice($invoice, InvoiceStatus::Cancelled, $actor);
                    $this->packages->release($ticket);
                }
            } else {
                foreach ($invoice->payments()->where('status', PaymentStatus::Verified)->get() as $payment) {
                    $this->oweRefund($payment, $event, 'event_batal', $actor, ['registration_id' => $ticket->id]);
                }
            }
            $ticket->update(['status' => 'batal', 'cancelled_at' => now()]);
        }
        TicketType::query()->where('event_id', $event->id)->update(['seats_taken' => 0]);
        foreach (Sponsorship::query()->where('event_id', $event->id)->where('status', '!=', 'batal')->orderBy('id')->get() as $sponsorship) {
            $this->cancelSponsorship($actor, $sponsorship, $reason, 'event_batal');
        }
        EventPaidRequest::query()->where('event_id', $event->id)->where('status', 'diajukan')->update(['status' => 'ditarik', 'updated_at' => now()]);
    }

    /** Verifikasi atau pengembalian yang belum selesai; menahan laporan terbit dan pemindahan sisa dana. */
    public function hasUnfinished(Event $event): bool
    {
        $account = $event->cash()->value('id');

        return EventRefund::query()->where('event_id', $event->id)->where('status', 'menunggu')->exists()
            || ($account !== null && Payment::query()->where('status', PaymentStatus::Pending)
                ->whereHas('invoice', fn ($q) => $q->where('financial_account_id', $account))->exists());
    }

    private function ticketPaid(Invoice $invoice, Payment $payment, User $verifier): void
    {
        $ticket = EventRegistration::query()->lockForUpdate()->findOrFail($invoice->reference_id);
        $event = $ticket->event;
        $this->packages->sell($ticket);
        if ($ticket->status !== 'menunggu_bayar') {
            $cause = $event->status === 'dibatalkan' ? 'event_batal' : 'terlambat';
            $this->oweRefund($payment, $event, $cause, $verifier, ['registration_id' => $ticket->id]);

            return;
        }
        $before = $ticket->attributesToArray();
        $ticket->update(['status' => 'lunas']);
        AuditLog::record($verifier, 'ticket.paid', $ticket, $event->organization_id, $before);
    }

    private function sponsorPaid(Invoice $invoice, Payment $payment, User $verifier): void
    {
        $sponsorship = Sponsorship::query()->lockForUpdate()->findOrFail($invoice->reference_id);
        $event = $sponsorship->event;
        if ($sponsorship->status === 'batal') {
            $cause = $event->status === 'dibatalkan' ? 'event_batal' : 'sponsorship_batal';
            $this->oweRefund($payment, $event, $cause, $verifier, ['sponsorship_id' => $sponsorship->id]);
            $invoice->refresh();
            if ($invoice->status->isOpen()) {
                $this->closeInvoice($invoice, InvoiceStatus::Cancelled, $verifier);
            }

            return;
        }
        $before = $sponsorship->attributesToArray();
        $received = min($sponsorship->committed_amount, $sponsorship->received_amount + $payment->amount);
        $sponsorship->update([
            'received_amount' => $received,
            'status' => $received === $sponsorship->committed_amount ? 'lunas' : 'diterima_sebagian',
        ]);
        AuditLog::record($verifier, 'sponsorship.received', $sponsorship, $event->organization_id, $before);
    }
}
