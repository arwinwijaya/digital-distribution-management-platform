<?php

namespace App\Services;

use App\Exceptions\PosOrderNotB2bException;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PosDeliveryDetail;
use App\Models\PosDeliveryReturn;
use App\Models\PosDeliveryReturnItem;
use App\Models\PosRefund;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * POS delivery rules (POS-2). The B2B delivery module is reused as is (assignment, driver scope, status history,
 * proof of delivery); this service only supplies the POS-specific eligibility, the fulfilment summary and the facts
 * about goods returned after a failed delivery.
 *
 * Money, stock and fulfilment stay on separate tracks: a POS order is Paid from checkout and delivery never changes
 * that, never moves stock, and a failed delivery never refunds. Stock is restored only by the POS refund service,
 * limited by what was confirmed returned and saleable here.
 */
class PosDeliveryService
{
    public const AWAITING_DRIVER = 'awaiting_driver';

    public function __construct(private readonly AuditLogService $audit) {}

    /** @return array<string, mixed>|null */
    public function summary(Order $order, ?PosDeliveryDetail $detail = null): ?array
    {
        $detail ??= PosDeliveryDetail::where('order_id', $order->id)->first();
        if (! $detail) {
            return null;
        }
        $delivery = Delivery::with('driver:id,name')->where('order_id', $order->id)->first();
        $return = $delivery ? PosDeliveryReturn::with('items')->where('delivery_id', $delivery->id)->first() : null;
        $items = $order->relationLoaded('items') ? $order->items : OrderItem::where('order_id', $order->id)->get();
        $names = $items->keyBy('id');

        return [
            'recipient_name' => $detail->recipient_name,
            'phone' => $detail->phone,
            'address' => $detail->address,
            'notes' => $detail->notes,
            'scheduled_for' => $detail->scheduled_for?->toIso8601String(),
            'fee' => (string) $detail->delivery_fee,
            'fee_mode' => $detail->fee_mode,
            'status' => $delivery?->status ?? self::AWAITING_DRIVER,
            'delivery_id' => $delivery?->id,
            'driver' => $delivery?->driver ? ['id' => $delivery->driver->id, 'name' => $delivery->driver->name] : null,
            'failure_reason' => $delivery?->failure_reason,
            'refunded' => PosRefund::where('order_id', $order->id)->exists(),
            'return' => $return ? [
                'recorded_at' => $return->created_at?->toIso8601String(),
                'notes' => $return->notes,
                'items' => $return->items->map(fn ($item) => [
                    'order_item_id' => $item->order_item_id,
                    'name' => $names->get($item->order_item_id)?->product_name_snapshot,
                    'quantity_returned' => $item->quantity_returned,
                    'quantity_saleable' => $item->quantity_saleable,
                ])->values()->all(),
            ] : null,
        ];
    }

    /**
     * Dispatch eligibility for assigning a driver to a POS order. Call with the order row locked.
     * Explicit and fail-closed: only a paid, un-refunded POS delivery order with no delivery yet.
     */
    public function assertAssignable(Order $order): void
    {
        $this->assertDeliveryOrder($order);
        if (PosRefund::where('order_id', $order->id)->exists()) {
            throw new ConflictHttpException('A refunded POS transaction cannot be dispatched.');
        }
        if (! Payment::where('order_id', $order->id)->where('status', Payment::STATUS_VERIFIED)->exists()) {
            throw new ConflictHttpException('A POS delivery needs a completed payment before dispatch.');
        }
        if (Delivery::where('order_id', $order->id)->exists()) {
            throw new ConflictHttpException('This order already has a delivery assignment.');
        }
    }

    /** The order must be a POS order that was sold for delivery. */
    public function assertDeliveryOrder(Order $order): void
    {
        if ($order->source !== Order::SOURCE_POS || $order->fulfillment_method !== 'delivery' || ! PosDeliveryDetail::where('order_id', $order->id)->exists()) {
            // Same stable contract as before POS-2: a POS order that was not sold for delivery is not dispatchable.
            throw new PosOrderNotB2bException;
        }
    }

    /** A refunded order may only be failed/closed, never started or completed. Call with the order locked. */
    public function assertCanProgress(Order $order, string $to): void
    {
        if ($to !== Delivery::FAILED && PosRefund::where('order_id', $order->id)->exists()) {
            throw new ConflictHttpException('This POS transaction was refunded; its delivery can no longer proceed.');
        }
    }

    /**
     * Upper bound for restocking on refund, by order item id. Null = no delivery constraint (cashier statement rules).
     * A delivery that is out with the driver blocks the refund; a failed one restocks only what was confirmed returned and
     * saleable. Call with the order row locked.
     *
     * @return array<int, int>|null
     */
    public function restockCap(Order $order): ?array
    {
        $delivery = Delivery::where('order_id', $order->id)->first();
        if (! $delivery) {
            return null;
        }
        if ($delivery->status === Delivery::IN_PROGRESS) {
            throw new ConflictHttpException('The goods are out for delivery; fail or complete the delivery before refunding.');
        }
        if ($delivery->status !== Delivery::FAILED) {
            return null;
        }
        $return = PosDeliveryReturn::where('delivery_id', $delivery->id)->first();

        return $return
            ? PosDeliveryReturnItem::where('pos_delivery_return_id', $return->id)->pluck('quantity_saleable', 'order_item_id')->map(fn ($q) => (int) $q)->all()
            : [];
    }

    /**
     * Record what came back after a failed delivery. Facts only: no stock movement happens here.
     *
     * @param  array{notes?: string|null, items: list<array{order_item_id: int, quantity_returned: int, quantity_saleable: int}>}  $data
     * @return array<string, mixed>
     */
    public function recordReturn(int $deliveryId, array $data, User $actor): array
    {
        $orderId = Delivery::query()->whereKey($deliveryId)->value('order_id');
        if (! $orderId) {
            throw new NotFoundHttpException('Delivery not found.');
        }

        return DB::transaction(function () use ($deliveryId, $orderId, $data, $actor): array {
            // Same lock order as every other POS delivery write: order, then delivery.
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $this->assertDeliveryOrder($order);
            $delivery = Delivery::lockForUpdate()->findOrFail($deliveryId);
            if ($delivery->status !== Delivery::FAILED) {
                throw new ConflictHttpException('Returned goods can only be recorded for a failed delivery.');
            }
            if (PosDeliveryReturn::where('delivery_id', $delivery->id)->exists()) {
                throw new ConflictHttpException('The return for this delivery was already recorded.');
            }
            if (PosRefund::where('order_id', $order->id)->exists()) {
                throw new ConflictHttpException('The transaction was already refunded; the return must be recorded before the refund.');
            }

            $sold = OrderItem::where('order_id', $order->id)->pluck('quantity', 'id');
            $seen = [];
            foreach ($data['items'] as $item) {
                $id = (int) $item['order_item_id'];
                if (! $sold->has($id) || isset($seen[$id])) {
                    throw ValidationException::withMessages(['items' => "Item {$id} tidak valid atau duplikat."]);
                }
                $seen[$id] = true;
                if ((int) $item['quantity_returned'] > (int) $sold[$id]) {
                    throw ValidationException::withMessages(['items' => "Jumlah kembali item {$id} melebihi jumlah terjual ({$sold[$id]})."]);
                }
                if ((int) $item['quantity_saleable'] > (int) $item['quantity_returned']) {
                    throw ValidationException::withMessages(['items' => "Jumlah layak jual item {$id} melebihi jumlah yang kembali."]);
                }
            }

            $return = PosDeliveryReturn::create(['delivery_id' => $delivery->id, 'order_id' => $order->id, 'recorded_by' => $actor->id, 'notes' => $data['notes'] ?? null]);
            foreach ($data['items'] as $item) {
                PosDeliveryReturnItem::create([
                    'pos_delivery_return_id' => $return->id, 'order_item_id' => (int) $item['order_item_id'],
                    'quantity_returned' => (int) $item['quantity_returned'], 'quantity_saleable' => (int) $item['quantity_saleable'],
                ]);
            }
            $this->audit->record('pos.delivery_return_recorded', 'delivery', $delivery->id, [
                'order_id' => $order->order_id, 'returned' => array_sum(array_column($data['items'], 'quantity_returned')),
                'saleable' => array_sum(array_column($data['items'], 'quantity_saleable')),
            ], 'success', $actor->id);

            return $this->summary($order->fresh(['items'])) ?? [];
        });
    }
}
