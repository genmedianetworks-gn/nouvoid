<?php

namespace App\Modules\Events\Http;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\ShopAccess;
use App\Modules\Events\Actions\Packages;
use App\Modules\Events\Actions\PaidEvents;
use App\Modules\Events\Actions\Tickets;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventPaidRequest;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\Models\TicketType;
use App\Modules\Events\SponsorshipAccess;
use App\Modules\Finance\Actions\SubmitPayment;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\EffectivePermissions;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TicketController extends Controller
{
    use ReadsIdempotencyKey;

    public function __construct(
        private readonly EventAccess $events,
        private readonly SponsorshipAccess $access,
        private readonly PaidEvents $paid,
        private readonly Tickets $tickets,
        private readonly EventMoneyResource $resource,
    ) {}

    public function submitRequest(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event, $this->events->canEdit($request->user(), $event));
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'ticket_plan' => ['required', 'string', 'max:1000']]);
        $paid = $this->paid->submit($request->user(), $event, $data['reason'], $data['ticket_plan']);

        return response()->json(['data' => $this->resource->request($paid, $request->user())], 201);
    }

    /** Pengajuan dari organisasi yang dikelola atau yang boleh diputuskan akun ini. */
    public function requests(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['event_id' => ['sometimes', 'integer']]);
        $rows = EventPaidRequest::query()->with('event.organization')
            ->when($data['event_id'] ?? null, fn ($q, $id) => $q->where('event_id', $id))->orderByDesc('id')->limit(200)->get()
            ->filter(fn (EventPaidRequest $r) => $this->events->canEdit($user, $r->event) || $this->access->canApprovePaid($user, $r->event));

        return response()->json(['data' => $rows->values()->map(fn (EventPaidRequest $r) => $this->resource->request($r, $user))]);
    }

    public function withdraw(Request $request, EventPaidRequest $paidRequest): JsonResponse
    {
        $this->allow($request, $paidRequest->event, $this->events->canEdit($request->user(), $paidRequest->event));
        $paid = $this->paid->withdraw($request->user(), $paidRequest);

        return response()->json(['data' => $this->resource->request($paid, $request->user())]);
    }

    public function decide(Request $request, EventPaidRequest $paidRequest, string $decision): JsonResponse
    {
        abort_unless($this->access->canApprovePaid($request->user(), $paidRequest->event), 403);
        $data = $request->validate(['note' => [$decision === 'reject' ? 'required' : 'nullable', 'string', 'max:500']]);
        $paid = $this->paid->decide($request->user(), $paidRequest, $decision === 'approve', $data['note'] ?? null);

        return response()->json(['data' => $this->resource->request($paid, $request->user())]);
    }

    public function mode(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event, $this->events->canManage($request->user(), $event));
        $data = $request->validate(['mode' => ['required', Rule::in(['gratis', 'berbayar'])]]);
        $event = $this->paid->changeMode($request->user(), $event, $data['mode']);

        return response()->json(['data' => ['id' => $event->id, 'mode' => $event->mode]]);
    }

    public function types(Request $request, Event $event): JsonResponse
    {
        $user = $request->user('sanctum');
        abort_unless($this->events->canView($user, $event), 404);
        $manage = $user !== null && $this->events->canEdit($user, $event);
        $types = $event->mode === 'berbayar' && ($manage || $this->paid->approved($event))
            ? TicketType::query()->where('event_id', $event->id)->with('bundleItems.product.variants')->orderBy('price')->get() : collect();

        return response()->json([
            'data' => $types->map(fn (TicketType $type) => $this->resource->type($event, $type, $manage)),
            'approved' => $this->paid->approved($event),
            'can_manage' => $manage,
            'refund_policy' => Tickets::REFUND_POLICY,
            'package' => [
                'deadline_at' => EventResource::time($event->package_deadline_at),
                'handover' => $event->handover, 'shipping_fee' => $event->shipping_fee,
            ],
        ]);
    }

    public function addType(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event, $this->events->canEdit($request->user(), $event));
        $type = $this->paid->saveType($request->user(), $event, null, $this->typeData($request, 'required'));

        return response()->json(['data' => $this->resource->type($event->refresh(), $type, true)], 201);
    }

    public function updateType(Request $request, TicketType $ticketType): JsonResponse
    {
        $event = $ticketType->event;
        $this->allow($request, $event, $this->events->canEdit($request->user(), $event));
        $type = $this->paid->saveType($request->user(), $event, $ticketType, $this->typeData($request, 'sometimes'));

        return response()->json(['data' => $this->resource->type($event, $type, true)]);
    }

    public function sales(Request $request, TicketType $ticketType, string $action): JsonResponse
    {
        $event = $ticketType->event;
        $this->allow($request, $event, $this->events->canEdit($request->user(), $event));
        $type = $this->paid->setSales($request->user(), $ticketType, $action === 'open' ? 'dibuka' : 'tutup');

        return response()->json(['data' => $this->resource->type($event, $type, true)]);
    }

    public function buy(Request $request, Event $event): JsonResponse
    {
        abort_unless($this->events->canView($request->user(), $event), 404);
        $data = $request->validate([
            'ticket_type_id' => ['required', 'integer'], 'attendee_name' => ['required', 'string', 'max:150'],
            'handover_method' => ['nullable', Rule::in(['ambil', 'kirim'])],
            'recipient_name' => ['nullable', 'string', 'max:150'],
            'recipient_phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
        ] + PackageController::GOODS_RULES);
        if (! $request->boolean('accept_refund_policy')) {
            $package = TicketType::query()->whereKey($data['ticket_type_id'])->whereHas('bundleItems')->exists();
            throw new DomainError('policy_not_accepted', $package ? Packages::POLICY : Tickets::REFUND_POLICY);
        }
        $choice = array_filter(array_diff_key($data, ['ticket_type_id' => 1, 'attendee_name' => 1]), fn ($value) => filled($value));
        $ticket = $this->tickets->buy($request->user(), $event, (int) $data['ticket_type_id'], trim($data['attendee_name']),
            $this->idempotencyKey($request), $choice);

        return response()->json(['data' => $this->resource->ticket($ticket->refresh())], $ticket->wasRecentlyCreated ? 201 : 200);
    }

    public function mine(Request $request): JsonResponse
    {
        $this->tickets->releaseExpired(buyerUserId: $request->user()->id);
        $rows = EventRegistration::query()->where('buyer_user_id', $request->user()->id)->whereNotNull('ticket_type_id')
            ->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (EventRegistration $r) => $this->resource->ticket($r))]);
    }

    public function show(Request $request, EventRegistration $registration): JsonResponse
    {
        $this->owns($request, $registration);
        $this->tickets->release($registration->id);

        return response()->json(['data' => $this->resource->ticket($registration->refresh())]);
    }

    public function cancel(Request $request, EventRegistration $registration): JsonResponse
    {
        $this->owns($request, $registration);

        return response()->json(['data' => $this->resource->ticket($this->tickets->cancel($request->user(), $registration))]);
    }

    /** Sudah transfer tetapi tiketnya lepas: buktinya tetap diterima lalu uangnya dikembalikan. */
    public function latePayment(Request $request, EventRegistration $registration, SubmitPayment $submit): JsonResponse
    {
        $this->owns($request, $registration);
        $data = $request->validate([
            'proof' => ['required', 'file', 'max:'.RuleSetting::int('payment_proof.max_kb')],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'transferred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.EffectivePermissions::today()],
            'bank_reference' => ['nullable', 'string', 'max:64'],
        ]);
        $invoice = $registration->invoice;
        if ($registration->status !== 'batal' || $invoice->status->isOpen()
            || $invoice->payments()->where('status', 'terverifikasi')->exists()) {
            throw new DomainError('invoice_not_payable', 'Bayar lewat tagihan tiket ini.', 409);
        }
        $data['amount'] = (int) $data['amount'];
        $payment = $submit->handle($request->user(), $invoice, $request->file('proof'), $data, true);

        return response()->json(['data' => $this->resource->ticket($registration->refresh())], $payment->wasRecentlyCreated ? 201 : 200);
    }

    public function sold(Request $request, Event $event, ShopAccess $shop): JsonResponse
    {
        $user = $request->user();
        // Alamat kirim hanya untuk ketua panitia dan penjual merchandise.
        $addresses = $this->events->role($user, $event) === 'ketua_panitia' || $shop->canSell($user, $event->organization);
        $this->allow($request, $event, $this->events->canAttend($user, $event) || $this->events->canHandleCash($user, $event));
        $this->tickets->releaseExpired($event->id);
        $rows = EventRegistration::query()->where('event_id', $event->id)->whereNotNull('ticket_type_id')
            ->with(['ticketType', 'invoice', 'goods'])->orderByDesc('id')->paginate(50);
        $count = fn (array $statuses) => EventRegistration::query()->where('event_id', $event->id)
            ->whereNotNull('ticket_type_id')->whereIn('status', $statuses)->count();

        return response()->json([
            'data' => collect($rows->items())->map(fn (EventRegistration $r) => [
                'id' => $r->id, 'attendee_name' => $r->guest_name ?? $r->display_name, 'type' => $r->ticketType->name,
                'price' => $r->price, 'status' => $r->status, 'pay_before' => EventResource::time($r->hold_expires_at),
                'invoice_id' => $r->invoice_id, 'invoice_number' => $r->invoice->number,
                'payment_pending' => $r->invoice->hasPendingPayment(),
                'goods' => EventMoneyResource::goods($r), 'goods_status' => $r->goods_status,
                'handover_method' => $r->handover_method, 'courier' => $r->courier, 'tracking_number' => $r->tracking_number,
                'can_hand_over' => $r->goods_status === 'menunggu' && $r->goods_stock === 'terjual',
                'recipient' => $addresses ? EventMoneyResource::recipient($r) : null,
            ]),
            'summary' => ['waiting' => $count(['menunggu_bayar']), 'paid' => $count(['lunas', 'hadir']), 'attended' => $count(['hadir'])],
            'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()],
        ]);
    }

    private function owns(Request $request, EventRegistration $registration): void
    {
        abort_unless($registration->ticket_type_id !== null && $registration->buyer_user_id === $request->user()->id, 404);
    }

    private function allow(Request $request, Event $event, bool $allowed): void
    {
        abort_unless($allowed || $this->events->canView($request->user(), $event), 404);
        abort_unless($allowed, 403);
    }

    private function typeData(Request $request, string $presence): array
    {
        $data = $request->validate([
            'name' => [$presence, 'string', 'max:80'],
            'price' => [$presence, 'integer', 'min:1', 'max:1000000000000'],
            'quota' => [$presence, 'integer', 'min:1', 'max:1000000'],
            'payment_hours' => [$presence, 'integer', 'min:1', 'max:168'],
            'sales_start_at' => [$presence, 'date'],
            'sales_end_at' => [$presence, 'date'],
        ]);
        foreach (['sales_start_at', 'sales_end_at'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = CarbonImmutable::parse($data[$key], 'Asia/Jakarta')->utc();
            }
        }

        return $data;
    }
}
