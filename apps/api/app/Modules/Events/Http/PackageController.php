<?php

namespace App\Modules\Events\Http;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\ShopAccess;
use App\Modules\Events\Actions\Packages;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\Models\TicketType;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PackageController extends Controller
{
    public const GOODS_RULES = [
        'goods' => ['sometimes', 'array', 'max:20'],
        'goods.*.bundle_item_id' => ['required', 'integer'],
        'goods.*.variant_id' => ['required', 'integer'],
    ];

    public function __construct(
        private readonly EventAccess $events,
        private readonly Packages $packages,
        private readonly EventMoneyResource $resource,
    ) {}

    public function settings(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event, $this->events->canEdit($request->user(), $event));
        $data = $request->validate([
            'package_deadline_at' => ['required', 'date'],
            'handover' => ['required', Rule::in(['ambil', 'kirim', 'keduanya'])],
            'shipping_fee' => ['required', 'integer', 'min:0', 'max:1000000000'],
        ]);
        $data['package_deadline_at'] = CarbonImmutable::parse($data['package_deadline_at'], 'Asia/Jakarta')->utc();
        $data['shipping_fee'] = $data['handover'] === 'ambil' ? 0 : (int) $data['shipping_fee'];
        $event = $this->packages->settings($request->user(), $event, $data);

        return response()->json(['data' => [
            'package_deadline_at' => EventResource::time($event->package_deadline_at),
            'handover' => $event->handover, 'shipping_fee' => $event->shipping_fee,
        ]]);
    }

    public function items(Request $request, TicketType $ticketType): JsonResponse
    {
        $event = $ticketType->event;
        $this->allow($request, $event, $this->events->canEdit($request->user(), $event));
        $data = $request->validate([
            'items' => ['present', 'array', 'max:5'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.color' => ['nullable', 'string', 'max:40'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10'],
            'items.*.unit_price' => ['required', 'integer', 'min:1', 'max:1000000000'],
        ]);
        $type = $this->packages->setItems($request->user(), $ticketType, $data['items']);

        return response()->json(['data' => $this->resource->type($event->refresh(), $type->load('bundleItems.product.variants'), true)]);
    }

    public function changeSize(Request $request, EventRegistration $registration): JsonResponse
    {
        abort_unless($registration->ticket_type_id !== null && $registration->buyer_user_id === $request->user()->id, 404);
        $data = $request->validate(['goods' => ['required', 'array', 'min:1', 'max:20']] + self::GOODS_RULES);
        $ticket = $this->packages->changeSize($request->user(), $registration, $data['goods']);

        return response()->json(['data' => $this->resource->ticket($ticket->refresh())]);
    }

    public function handOver(Request $request, EventRegistration $registration, ShopAccess $shop): JsonResponse
    {
        $user = $request->user();
        abort_unless($registration->ticket_type_id !== null, 404);
        $event = $registration->event;
        $this->allow($request, $event, $this->events->canAttend($user, $event) || $shop->canSell($user, $event->organization));
        $data = $request->validate([
            'status' => ['required', Rule::in(['diambil', 'dikirim'])],
            'courier' => ['nullable', 'string', 'max:60'],
            'tracking_number' => ['nullable', 'string', 'max:64'],
        ]);
        $ticket = $this->packages->handOver($user, $registration, $data);

        return response()->json(['data' => [
            'id' => $ticket->id, 'goods_status' => $ticket->goods_status,
            'courier' => $ticket->courier, 'tracking_number' => $ticket->tracking_number,
        ]]);
    }

    /** Rekap ukuran untuk vendor: tanpa nama pembeli. */
    public function recap(Request $request, Event $event, ShopAccess $shop): JsonResponse
    {
        $user = $request->user();
        $this->allow($request, $event, $this->events->canAttend($user, $event)
            || $this->events->canHandleCash($user, $event) || $shop->canSell($user, $event->organization));
        $recap = $this->packages->recap($event);

        return response()->json(['deadline_at' => EventResource::time($recap['deadline_at'])] + $recap);
    }

    private function allow(Request $request, Event $event, bool $allowed): void
    {
        abort_unless($allowed || $this->events->canView($request->user(), $event), 404);
        abort_unless($allowed, 403);
    }
}
