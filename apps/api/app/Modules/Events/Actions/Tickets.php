<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Commerce\Actions\Holds;
use App\Modules\Events\CommitteeRoles;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\Models\RegistrationGoods;
use App\Modules\Events\Models\TicketType;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Beli dan batal tiket. Satu pesanan satu tiket satu invoice; kuota ditahan selama batas bayar. */
class Tickets
{
    public const REFUND_POLICY = 'Uang tiket hanya dikembalikan bila penyelenggara membatalkan event. Bila Anda membatalkan sendiri, uang tidak dikembalikan.';

    public function __construct(
        private readonly EventMoney $money,
        private readonly IssueInvoice $invoices,
        private readonly PaidEvents $paid,
        private readonly CommitteeRoles $committee,
        private readonly Packages $packages,
        private readonly Holds $holds,
    ) {}

    /** @param  array<string, mixed>  $choice  pilihan barang dan serah terima untuk tiket paket */
    public function buy(User $user, Event $event, int $typeId, string $attendee, string $key, array $choice = []): EventRegistration
    {
        // Tahanan yang lewat batas dilepas dulu, sehingga kuota tidak menunggu scheduler.
        $this->releaseExpired($event->id);
        if ($choice['goods'] ?? []) {
            $this->holds->releaseForVariants(array_map('intval', array_column($choice['goods'], 'variant_id')));
        }

        return DB::transaction(function () use ($user, $event, $typeId, $attendee, $key, $choice) {
            // Kunci akun: batas pesanan belum dibayar tidak bisa dilewati dengan kirim bersamaan.
            User::query()->lockForUpdate()->findOrFail($user->id);
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $fingerprint = hash('sha256', json_encode([$user->id, $typeId, $attendee, ...($choice === [] ? [] : [$choice])]));
            $existing = EventRegistration::query()->where('event_id', $event->id)->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                if ($existing->request_fingerprint !== $fingerprint) {
                    throw new DomainError('idempotency_conflict', 'Kunci ini sudah dipakai untuk kiriman lain.', 409);
                }

                return $existing;
            }

            $type = TicketType::query()->where('event_id', $event->id)->lockForUpdate()->find($typeId);
            if ($event->mode !== 'berbayar' || $type === null || ! $this->onSale($event, $type)) {
                throw new DomainError('sales_closed', 'Penjualan tiket ini tidak sedang dibuka.', 409);
            }
            $unpaid = EventRegistration::query()->where('buyer_user_id', $user->id)->where('status', 'menunggu_bayar')->count();
            if ($unpaid >= RuleSetting::int('tickets.max_unpaid')) {
                throw new DomainError('too_many_unpaid', 'Selesaikan dulu tiket yang belum dibayar.', 409);
            }
            if ($type->seats_taken >= $type->quota || ($event->quota !== null && $event->seats_taken >= $event->quota)) {
                throw new DomainError('sold_out', 'Tiket sudah habis.', 409);
            }
            $account = $event->cash()->where('status', 'aktif')->first()
                ?? throw new DomainError('account_not_set', 'Kas event belum dibuat.', 409);

            $plan = $this->packages->plan($event, $type, $choice);
            $price = $type->price + $plan['goods_amount'] + $plan['shipping_fee'];

            $deadline = now()->addHours($type->payment_hours)->startOfSecond();
            if ($event->starts_at->isFuture() && $event->starts_at->lessThan($deadline)) {
                $deadline = $event->starts_at;
            }
            $ticket = EventRegistration::query()->create($plan['attributes'] + [
                'event_id' => $event->id, 'ticket_type_id' => $type->id, 'buyer_user_id' => $user->id,
                'guest_name' => $attendee, 'display_name' => $this->mask($attendee), 'price' => $price,
                'ticket_amount' => $type->price, 'goods_amount' => $plan['goods_amount'], 'shipping_fee' => $plan['shipping_fee'],
                'status' => 'menunggu_bayar', 'qr_nonce' => Str::random(32), 'consented_at' => now(),
                'policy_accepted_at' => now(), 'hold_expires_at' => $deadline,
                'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
            ]);
            $invoice = $this->invoices->handle(
                $event->organization, $user, InvoicePurpose::Ticket, 'event_registrations', $ticket->id, "tiket-{$ticket->id}",
                amount: $price, actor: $user, dueAt: $deadline, expires: true, account: $account,
            );
            $ticket->update(['invoice_id' => $invoice->id]);
            $this->packages->hold($ticket, $plan['lines']);
            $event->increment('seats_taken');
            $type->increment('seats_taken');
            AuditLog::record($user, 'ticket.ordered', $ticket, $event->organization_id);

            return $ticket;
        });
    }

    /** Peserta batal sendiri: tiket lunas tidak dikembalikan uangnya. */
    public function cancel(User $user, EventRegistration $ticket): EventRegistration
    {
        return DB::transaction(function () use ($user, $ticket) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($ticket->invoice_id);
            $ticket = EventRegistration::query()->lockForUpdate()->findOrFail($ticket->id);
            if ($ticket->status === 'batal') {
                return $ticket;
            }
            if (! in_array($ticket->status, ['menunggu_bayar', 'lunas'], true) || ! in_array($ticket->event->status, Event::OPEN, true)) {
                throw new DomainError('not_cancellable', 'Tiket ini tidak bisa dibatalkan lagi.', 409);
            }
            if ($ticket->status === 'menunggu_bayar') {
                if ($invoice->hasPendingPayment()) {
                    throw new DomainError('payment_pending_exists', 'Bukti bayar Anda sedang diperiksa.', 409);
                }
                $this->money->closeInvoice($invoice, InvoiceStatus::Cancelled, $user);
            }
            $this->money->releaseSeat($ticket, $user);

            return $ticket;
        });
    }

    /** Bukti yang dikirim tepat waktu menahan kursi sampai bendahara memutuskan. */
    public function release(int $ticketId): bool
    {
        return DB::transaction(function () use ($ticketId) {
            $invoice = Invoice::query()->lockForUpdate()->find(EventRegistration::query()->whereKey($ticketId)->value('invoice_id'));
            $ticket = EventRegistration::query()->lockForUpdate()->find($ticketId);
            if ($ticket === null || $invoice === null || $ticket->status !== 'menunggu_bayar'
                || $ticket->hold_expires_at->isFuture() || $invoice->hasPendingPayment() || ! $invoice->status->isOpen()) {
                return false;
            }
            $this->money->closeInvoice($invoice, InvoiceStatus::Expired, null);
            $this->money->releaseSeat($ticket, null);

            return true;
        });
    }

    public function releaseExpired(?int $eventId = null, ?int $buyerUserId = null): int
    {
        return EventRegistration::query()->where('status', 'menunggu_bayar')->where('hold_expires_at', '<=', now())
            ->when($eventId, fn ($q) => $q->where('event_id', $eventId))
            ->when($buyerUserId !== null, fn ($q) => $q->where('buyer_user_id', $buyerUserId))
            ->orderBy('id')->pluck('id')
            // Satu tahanan yang gagal dilepas tidak boleh menahan yang lain; dicoba lagi pada putaran berikut.
            ->filter(fn (int $id) => rescue(fn () => $this->release($id), false))->count();
    }

    /** Tahanan paket yang lewat batas dan memegang varian ini, di event mana pun. */
    public function releaseExpiredForVariants(array $variantIds): int
    {
        return EventRegistration::query()->where('status', 'menunggu_bayar')->where('hold_expires_at', '<=', now())
            ->whereIn('id', RegistrationGoods::query()->whereIn('product_variant_id', $variantIds)->select('registration_id'))
            ->orderBy('id')->pluck('id')->filter(fn (int $id) => $this->release($id))->count();
    }

    public function onSale(Event $event, TicketType $type): bool
    {
        return $type->status === 'dibuka' && in_array($event->status, Event::OPEN, true) && $event->ends_at->isFuture()
            && $type->sales_start_at->lessThanOrEqualTo(now()) && $type->sales_end_at->isFuture()
            && $this->committee->isOpen($event->organization) && $this->paid->approved($event);
    }

    private function mask(string $name): string
    {
        $words = preg_split('/\s+/', trim($name));
        $first = array_shift($words);

        return trim($first.' '.implode(' ', array_map(fn (string $w) => mb_strtoupper(mb_substr($w, 0, 1)).'.', $words)));
    }
}
