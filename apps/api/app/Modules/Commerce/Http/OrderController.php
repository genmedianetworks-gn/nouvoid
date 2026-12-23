<?php

namespace App\Modules\Commerce\Http;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Actions\OrderFlow;
use App\Modules\Commerce\Actions\PlaceOrder;
use App\Modules\Commerce\Actions\Refunds;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderRefund;
use App\Modules\Commerce\Models\Shipment;
use App\Modules\Commerce\ShopAccess;
use App\Modules\Finance\FinanceAccess;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use App\Modules\Finance\InvoiceAccess;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    use ReadsIdempotencyKey;

    private const WITH = ['seller', 'items', 'shipments', 'refunds', 'invoice.organization', 'invoice.payments', 'invoice.payerUser'];

    public function __construct(
        private readonly ShopAccess $access,
        private readonly ShopResource $resource,
        private readonly OrderFlow $flow,
    ) {}

    public function store(Request $request, PlaceOrder $place): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.variant_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'shipping_rate_id' => ['required', 'integer', 'min:1'],
            'recipient_name' => ['required', 'string', 'max:150'],
            'recipient_phone' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{8,20}$/'],
            'address' => ['nullable', 'string', 'max:500'],
        ]);
        $data['address'] ??= null;
        $data['shipping_rate_id'] = (int) $data['shipping_rate_id'];
        $order = $place->handle($request->user(), $data, $this->idempotencyKey($request));

        return $this->respond($request, $order, $order->wasRecentlyCreated ? 201 : 200);
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->page($request, Order::query()->where('buyer_user_id', $request->user()->id));
    }

    public function sales(Request $request, Organization $organization): JsonResponse
    {
        abort_unless($this->access->canFulfil($request->user(), $organization), 403);

        return $this->page($request, Order::query()->where('seller_organization_id', $organization->id));
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $this->view($request, $order);

        return $this->respond($request, $order);
    }

    public function cancel(Request $request, Order $order): JsonResponse
    {
        $this->buyer($request, $order);

        return $this->respond($request, $this->flow->cancelByBuyer($request->user(), $order));
    }

    public function cancelBySeller(Request $request, Order $order): JsonResponse
    {
        $this->seller($request, $order);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->respond($request, $this->flow->cancelBySeller($request->user(), $order, $data['reason']));
    }

    public function process(Request $request, Order $order): JsonResponse
    {
        $this->fulfiller($request, $order);

        return $this->respond($request, $this->flow->process($request->user(), $order));
    }

    /** Penjual atau pembeli. */
    public function complete(Request $request, Order $order): JsonResponse
    {
        $this->view($request, $order);

        return $this->respond($request, $this->flow->complete($request->user(), $order));
    }

    public function addShipment(Request $request, Order $order): JsonResponse
    {
        $this->fulfiller($request, $order);
        $data = $request->validate([
            'courier' => ['required', 'string', 'max:60'],
            'tracking_number' => ['nullable', 'string', 'max:64'],
        ]);

        return response()->json(['data' => $this->resource->shipment($this->flow->addShipment($request->user(), $order, $data))], 201);
    }

    public function updateShipment(Request $request, Shipment $shipment): JsonResponse
    {
        $this->fulfiller($request, $shipment->order);
        $data = $request->validate([
            'courier' => ['sometimes', 'string', 'max:60'],
            'tracking_number' => ['nullable', 'string', 'max:64'],
            'status' => ['sometimes', 'in:disiapkan,dikirim,diterima'],
        ]);

        return response()->json(['data' => $this->resource->shipment($this->flow->updateShipment($request->user(), $shipment, $data))]);
    }

    public function latePayment(Request $request, Order $order, Refunds $refunds): JsonResponse
    {
        $this->buyer($request, $order);
        $data = $request->validate([
            'proof' => ['required', 'file', 'max:'.RuleSetting::int('payment_proof.max_kb')],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'transferred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.EffectivePermissions::today()],
            'bank_reference' => ['nullable', 'string', 'max:64'],
        ]);
        $data['amount'] = (int) $data['amount'];
        $payment = $refunds->submitLate($request->user(), $order, $request->file('proof'), $data);

        return $this->respond($request, $order->refresh(), $payment->wasRecentlyCreated ? 201 : 200);
    }

    public function confirmLate(Request $request, Payment $payment, InvoiceAccess $invoices, Refunds $refunds): JsonResponse
    {
        abort_unless($invoices->canView($request->user(), $payment->invoice), 404);
        abort_unless($invoices->isVerifier($request->user(), $payment->invoice), 403);
        $data = $request->validate(['bank_reference' => ['nullable', 'string', 'max:64']]);
        $refund = $refunds->confirmLate($request->user(), $payment, $data['bank_reference'] ?? null);

        return response()->json(['data' => $this->resource->refund($refund, $request->user())]);
    }

    public function refunds(Request $request, Organization $organization): JsonResponse
    {
        abort_unless($this->access->canSell($request->user(), $organization), 403);

        return response()->json(['data' => OrderRefund::query()->where('organization_id', $organization->id)->with('order')
            ->orderByDesc('id')->limit(100)->get()->map(fn (OrderRefund $r) => $this->resource->refund($r, $request->user()))]);
    }

    public function recordRefund(Request $request, OrderRefund $orderRefund, Refunds $refunds): JsonResponse
    {
        $order = $orderRefund->order;
        $this->view($request, $order);
        // Bendahara penjual yang mencatat; uang ini bukan milik organisasi, jadi tanpa voting.
        abort_unless(app(FinanceAccess::class)->canRecordCash($request->user(), $order->seller), 403);
        $data = $request->validate([
            'bank_reference' => ['required', 'string', 'max:64'],
            'refunded_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.EffectivePermissions::today()],
        ]);
        $refund = $refunds->record($request->user(), $orderRefund, $data['bank_reference'], $data['refunded_on']);

        return response()->json(['data' => $this->resource->refund($refund, $request->user())]);
    }

    private function view(Request $request, Order $order): void
    {
        abort_unless($this->access->canViewOrder($request->user(), $order), 404);
    }

    private function buyer(Request $request, Order $order): void
    {
        $this->view($request, $order);
        abort_unless($this->access->isBuyer($request->user(), $order), 403);
    }

    private function seller(Request $request, Order $order): void
    {
        $this->view($request, $order);
        abort_unless($this->access->canSell($request->user(), $order->seller), 403);
    }

    private function fulfiller(Request $request, Order $order): void
    {
        $this->view($request, $order);
        abort_unless($this->access->canFulfil($request->user(), $order->seller), 403);
    }

    private function respond(Request $request, Order $order, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->resource->order($order->refresh()->load(self::WITH), $request->user())], $status);
    }

    private function page(Request $request, Builder $query): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'in:menunggu_bayar,dibayar,diproses,dikirim,selesai,batal'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $page = $query->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with(self::WITH)->orderByDesc('id')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Order $order) => $this->resource->order($order, $request->user())),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }
}
