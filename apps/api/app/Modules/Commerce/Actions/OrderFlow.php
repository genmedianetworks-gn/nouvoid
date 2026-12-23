<?php

namespace App\Modules\Commerce\Actions;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderRefund;
use App\Modules\Commerce\Models\Shipment;
use App\Modules\Finance\Actions\CloseInvoice;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Perpindahan status pesanan dan pengiriman. Lompatan ditolak di sini dan di database. */
class OrderFlow
{
    public function __construct(private readonly Holds $holds, private readonly CloseInvoice $invoices) {}

    public function cancelByBuyer(User $user, Order $order): Order
    {
        return DB::transaction(function () use ($user, $order) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($order->invoice_id);
            $order = $this->locked($order, 'menunggu_bayar');
            if ($invoice->hasPendingPayment()) {
                throw new DomainError('payment_pending_exists', 'Bukti bayar Anda sedang diperiksa.', 409);
            }
            $this->invoices->cancel($invoice, $user);
            $this->holds->cancel($order, 'Dibatalkan pembeli.', $user);

            return $order;
        });
    }

    /** Sudah dibayar tetapi tidak bisa dipenuhi: barang kembali ke stok dan uang harus dikembalikan. */
    public function cancelBySeller(User $user, Order $order, string $reason): Order
    {
        return DB::transaction(function () use ($user, $order, $reason) {
            $order = $this->locked($order, 'dibayar', 'diproses');
            $payment = $order->invoice->payments()->where('status', PaymentStatus::Verified)->firstOrFail();
            $this->holds->adjust($order, stock: 1, reserved: 0);
            $before = $order->attributesToArray();
            $order->update(['status' => 'batal', 'cancel_reason' => $reason, 'cancelled_by' => $user->id]);
            AuditLog::record($user, 'order.cancelled', $order, $order->seller_organization_id, $before);
            $refund = OrderRefund::query()->create([
                'organization_id' => $order->seller_organization_id, 'order_id' => $order->id, 'payment_id' => $payment->id,
                'amount' => $payment->amount, 'cause' => 'dibatalkan_penjual', 'status' => 'menunggu', 'created_by' => $user->id,
            ]);
            AuditLog::record($user, 'order.refund_opened', $refund, $order->seller_organization_id);

            return $order;
        });
    }

    public function process(User $user, Order $order): Order
    {
        return DB::transaction(function () use ($user, $order) {
            $order = $this->locked($order, 'dibayar');
            $this->move($user, $order, 'diproses');

            return $order;
        });
    }

    public function complete(User $user, Order $order): Order
    {
        return DB::transaction(function () use ($user, $order) {
            $order = $this->locked($order, 'dikirim');
            if ($order->shipments()->where('status', 'disiapkan')->exists()) {
                throw new DomainError('shipment_not_sent', 'Masih ada pengiriman yang belum dikirim.', 409);
            }
            foreach ($order->shipments()->where('status', 'dikirim')->get() as $shipment) {
                $shipment->update(['status' => 'diterima', 'received_on' => EffectivePermissions::today()]);
            }
            $order->completed_at = now();
            $this->move($user, $order, 'selesai');

            return $order;
        });
    }

    /** @param  array{courier: string, tracking_number?: ?string}  $data */
    public function addShipment(User $user, Order $order, array $data): Shipment
    {
        return DB::transaction(function () use ($user, $order, $data) {
            $order = $this->locked($order, 'diproses', 'dikirim');
            $shipment = Shipment::query()->create($data + ['order_id' => $order->id, 'status' => 'disiapkan', 'created_by' => $user->id]);
            AuditLog::record($user, 'shipment.created', $shipment, $order->seller_organization_id);

            return $shipment->refresh();
        });
    }

    /** @param  array{courier?: string, tracking_number?: ?string, status?: string}  $data */
    public function updateShipment(User $user, Shipment $shipment, array $data): Shipment
    {
        return DB::transaction(function () use ($user, $shipment, $data) {
            $order = $this->locked($shipment->order, 'diproses', 'dikirim');
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
            $status = $data['status'] ?? $shipment->status;
            $next = ['disiapkan' => 'dikirim', 'dikirim' => 'diterima'];
            if ($status !== $shipment->status && ($next[$shipment->status] ?? null) !== $status) {
                throw $this->invalid();
            }
            $shipment->fill($data);
            if ($status !== 'disiapkan' && ! $order->is_pickup && blank($shipment->tracking_number)) {
                throw new DomainError('tracking_required', 'Isi nomor resi sebelum menandai dikirim.');
            }
            if ($status !== 'disiapkan') {
                $shipment->shipped_on ??= EffectivePermissions::today();
            }
            if ($status === 'diterima') {
                $shipment->received_on ??= EffectivePermissions::today();
            }
            $shipment->save();
            AuditLog::record($user, 'shipment.updated', $shipment, $order->seller_organization_id);

            // Pengiriman pertama yang berangkat memindahkan pesanan ke dikirim.
            if ($status === 'dikirim' && $order->status === 'diproses') {
                $this->move($user, $order, 'dikirim');
            }

            return $shipment;
        });
    }

    private function locked(Order $order, string ...$allowed): Order
    {
        $order = Order::query()->lockForUpdate()->findOrFail($order->id);
        if (! in_array($order->status, $allowed, true)) {
            throw $this->invalid();
        }

        return $order;
    }

    private function move(User $user, Order $order, string $status): void
    {
        $before = $order->getOriginal();
        unset($before['recipient_name'], $before['recipient_phone'], $before['address']);
        $order->status = $status;
        $order->save();
        AuditLog::record($user, "order.{$status}", $order, $order->seller_organization_id, $before);
    }

    private function invalid(): DomainError
    {
        return new DomainError('invalid_transition', 'Status tidak bisa dipindahkan ke situ.', 409);
    }
}
