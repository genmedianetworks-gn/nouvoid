<?php

namespace App\Modules\Events\Http;

use App\Http\Controllers\Controller;
use App\Modules\Events\Actions\EventRefunds;
use App\Modules\Events\Actions\SurplusTransfers;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventRefund;
use App\Modules\Events\SponsorshipAccess;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use App\Modules\Governance\EffectivePermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pengembalian dana sponsor dan tiket, serta pemindahan sisa dana ke kas umum. */
class EventFundController extends Controller
{
    use ReadsIdempotencyKey;

    public function __construct(
        private readonly EventAccess $events,
        private readonly SponsorshipAccess $access,
        private readonly EventMoneyResource $resource,
    ) {}

    public function refunds(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->events->canView($user, $event), 404);
        abort_unless($this->access->canRefund($user, $event) || $this->events->canViewCash($user, $event), 403);
        $rows = EventRefund::query()->where('event_id', $event->id)->with(['registration', 'sponsorship', 'event'])->orderBy('id')->get();

        return response()->json(['data' => $rows->map(fn (EventRefund $r) => $this->resource->refund($r, $user))]);
    }

    public function record(Request $request, EventRefund $eventRefund, EventRefunds $refunds): JsonResponse
    {
        abort_unless($this->access->canRefund($request->user(), $eventRefund->event), 403);
        $data = $request->validate([
            'amount' => ['sometimes', 'integer', 'min:0', 'max:1000000000000'],
            'bank_reference' => ['nullable', 'string', 'max:64'],
            'refunded_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.EffectivePermissions::today()],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        if (isset($data['amount'])) {
            $data['amount'] = (int) $data['amount'];
        }
        $refund = $refunds->record($request->user(), $eventRefund, $data);

        return response()->json(['data' => $this->resource->refund($refund, $request->user())]);
    }

    public function surplus(Request $request, Event $event, SurplusTransfers $transfers): JsonResponse
    {
        abort_unless($this->events->canView($request->user(), $event), 404);
        abort_unless($this->events->isOrgTreasurer($request->user(), $event), 403);
        $row = $transfers->handle($request->user(), $event, $this->idempotencyKey($request));

        return response()->json(['data' => ['id' => $row->id, 'amount' => $row->amount, 'held_amount' => $row->held_amount]],
            $row->wasRecentlyCreated ? 201 : 200);
    }
}
