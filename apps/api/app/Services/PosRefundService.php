<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PosRefund;
use App\Models\PosRefundItem;
use App\Models\User;
use App\Support\ConcurrencyTestBarrier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * POS full refund after payment (D7/D8). Not the B2B payment reversal: the original order, invoice and payment are
 * never modified; the refund is a separate immutable record and the only stock effect is a ledger movement for
 * goods the actor states were physically returned and are saleable.
 *
 * The system records the refund; it does not move money. `reference` is the actor's own text describing how the funds
 * were returned (required for cash as well) and no payment-provider reference is ever generated.
 */
class PosRefundService
{
    public function __construct(
        private readonly StockLedgerService $ledger,
        private readonly AuditLogService $audit,
        private readonly PosCheckoutService $checkout,
    ) {}

    /**
     * @param  array{reason: string, reference: string, idempotency_key: string, items?: list<array{order_item_id: int, quantity_restocked: int}>}  $data
     * @return array{receipt: array<string, mixed>, replayed: bool}
     */
    public function refund(int $orderId, array $data, User $actor): array
    {
        $restock = $this->restockMap($data['items'] ?? []);
        $hash = hash('sha256', json_encode([$orderId, $restock, trim($data['reason']), trim($data['reference'])]));

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $replayed = DB::transaction(fn () => $this->run($orderId, $data, $restock, $hash, $actor));

                return ['receipt' => $this->checkout->receiptFor($orderId), 'replayed' => $replayed];
            } catch (QueryException $exception) {
                // Lost a race on the unique order/idempotency key: read the winner back and replay or conflict.
                $winner = PosRefund::where('order_id', $orderId)->first();
                if ($winner) {
                    $this->assertReplayable($winner, $data['idempotency_key'], $hash);

                    return ['receipt' => $this->checkout->receiptFor($orderId), 'replayed' => true];
                }
                if ($attempt === 2) {
                    throw $exception;
                }
                usleep(10000 * ($attempt + 1));
            }
        }

        throw new \LogicException('Unable to complete POS refund.');
    }

    /** @param array<int, int> $restock order_item_id => quantity */
    private function run(int $orderId, array $data, array $restock, string $hash, User $actor): bool
    {
        // Test-only barrier: both racing requests are inside their transaction before either locks. Gated.
        if (config('orders.concurrency_barrier_enabled', false)) {
            ConcurrencyTestBarrier::await('payment');
        }

        // Lock order: order, then products by ascending id (the same ordering checkout uses).
        $order = Order::query()->where('source', Order::SOURCE_POS)->lockForUpdate()->find($orderId);
        if (! $order) {
            throw new NotFoundHttpException('POS transaction not found.');
        }

        $existing = PosRefund::where('order_id', $order->id)->first();
        if ($existing) {
            $this->assertReplayable($existing, $data['idempotency_key'], $hash);

            return true;
        }
        if (PosRefund::where('idempotency_key', $data['idempotency_key'])->exists()) {
            throw ValidationException::withMessages(['idempotency_key' => 'Kunci idempotensi sudah dipakai untuk transaksi lain.']);
        }

        $payment = Payment::query()->where('order_id', $order->id)->where('status', Payment::STATUS_VERIFIED)->first();
        if (! $payment) {
            throw new ConflictHttpException('This POS transaction has no completed payment to refund.');
        }

        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get()->keyBy('id');
        // POS delivery: a failed delivery restocks only what was confirmed returned and saleable; goods out block the refund.
        $cap = app(PosDeliveryService::class)->restockCap($order);
        foreach ($restock as $itemId => $quantity) {
            $line = $items->get($itemId);
            if (! $line) {
                throw ValidationException::withMessages(['items' => "Item {$itemId} bukan bagian dari transaksi ini."]);
            }
            if ($cap !== null && $quantity > ($cap[$itemId] ?? 0)) {
                $allowed = $cap[$itemId] ?? 0;
                throw ValidationException::withMessages(['items' => "Jumlah kembali untuk {$line->product_name_snapshot} melebihi yang dikonfirmasi kembali dan layak jual dari pengiriman gagal ({$allowed})."]);
            }
            if ($quantity > (int) $line->quantity) {
                throw ValidationException::withMessages(['items' => "Jumlah kembali untuk {$line->product_name_snapshot} melebihi jumlah terjual ({$line->quantity})."]);
            }
        }

        $refund = PosRefund::create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'amount' => $payment->amount,            // always the original payment: full refund only
            'payment_method' => $payment->payment_method,
            'reason' => trim($data['reason']),
            'reference' => trim($data['reference']),
            'refunded_by' => $actor->id,
            'idempotency_key' => $data['idempotency_key'],
            'payload_hash' => $hash,
        ]);

        // Products are locked in ascending id order by the ledger; collect and sort first.
        $lines = $items->sortBy('product_id');
        foreach ($lines as $line) {
            $returned = $restock[$line->id] ?? 0;
            PosRefundItem::create([
                'pos_refund_id' => $refund->id,
                'order_item_id' => $line->id,
                'product_id' => $line->product_id,
                'quantity_sold' => $line->quantity,
                'quantity_restocked' => $returned,
            ]);
            if ($returned > 0) {
                $this->ledger->restock((int) $line->product_id, $returned, 'pos_refund', $refund->id, $actor->id, 'Refund POS '.$order->order_id);
            }
        }

        $this->audit->record('pos.refund', 'order', $order->id, [
            'order_id' => $order->order_id, 'refund_id' => $refund->id, 'amount' => (string) $refund->amount,
            'payment_method' => $refund->payment_method, 'reason' => $refund->reason, 'reference' => $refund->reference,
            'units_restocked' => array_sum($restock),
        ], 'success', $actor->id);

        return false;
    }

    private function assertReplayable(PosRefund $existing, string $key, string $hash): void
    {
        if ($existing->idempotency_key !== $key) {
            // A different key on an already-refunded transaction is a second refund attempt.
            throw new ConflictHttpException('This POS transaction has already been refunded.');
        }
        if ($existing->payload_hash !== $hash) {
            throw ValidationException::withMessages(['idempotency_key' => 'Kunci idempotensi sudah dipakai dengan isi refund yang berbeda.']);
        }
    }

    /**
     * @param  list<array{order_item_id: int, quantity_restocked: int}>  $items
     * @return array<int, int>
     */
    private function restockMap(array $items): array
    {
        $map = [];
        foreach ($items as $item) {
            $map[(int) $item['order_item_id']] = ($map[(int) $item['order_item_id']] ?? 0) + (int) $item['quantity_restocked'];
        }
        ksort($map);

        return array_filter($map, fn (int $quantity) => $quantity > 0);
    }
}
