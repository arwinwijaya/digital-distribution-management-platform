<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock ledger over `products.stock_quantity` (the balance of record).
 *
 * Every balance change goes through here or is mirrored here, so the ledger
 * can be reconciled against the balance. Opening stock is never invented:
 * history starts with the first recorded movement.
 */
class StockLedgerService
{
    public const IN = 'stock_in';

    public const OUT = 'stock_out';

    public const ADJUSTMENT = 'adjustment';

    public const ORDER_DEDUCTION = 'order_deduction';

    public const POS_SALE = 'pos_sale';

    public const POS_REFUND = 'pos_refund';

    /** BD-08: compensating movement written when a valid B2B cancellation releases previously deducted stock. */
    public const ORDER_CANCELLATION = 'order_cancellation';

    /**
     * Manual movement under a row lock. `stock_in`/`stock_out` take a positive
     * quantity; `adjustment` takes a signed non-zero change. A retried
     * idempotency key returns the original movement without a second change.
     */
    public function move(int $productId, string $type, int $quantity, string $reason, ?int $userId, ?string $idempotencyKey = null): StockMovement
    {
        return DB::transaction(function () use ($productId, $type, $quantity, $reason, $userId, $idempotencyKey): StockMovement {
            $product = Product::lockForUpdate()->findOrFail($productId);

            if ($idempotencyKey !== null) {
                $existing = StockMovement::where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ($existing->product_id !== $product->id || $existing->type !== $type || abs($existing->quantity_change) !== abs($quantity)) {
                        throw ValidationException::withMessages(['idempotency_key' => 'Kunci idempotensi sudah dipakai untuk pergerakan lain.']);
                    }

                    return $existing;
                }
            }

            $change = match ($type) {
                self::IN => abs($quantity),
                self::OUT => -abs($quantity),
                self::ADJUSTMENT => $quantity,
                default => throw ValidationException::withMessages(['type' => 'Jenis pergerakan tidak valid.']),
            };
            if ($change === 0) {
                throw ValidationException::withMessages(['quantity' => 'Jumlah tidak boleh nol.']);
            }

            $balance = (int) $product->stock_quantity + $change;
            if ($balance < 0) {
                throw ValidationException::withMessages(['quantity' => "Stok tidak mencukupi. Saldo saat ini {$product->stock_quantity}."]);
            }

            $product->stock_quantity = $balance;
            $product->save();

            return StockMovement::create([
                'product_id' => $product->id,
                'type' => $type,
                'quantity_change' => $change,
                'balance_after' => $balance,
                'reason' => $reason,
                'user_id' => $userId,
                'idempotency_key' => $idempotencyKey,
            ]);
        });
    }

    /**
     * Return goods that were physically returned AND saleable to stock after a POS refund. Locks the product,
     * increases the balance and writes the ledger row in one step so refund and ledger can never disagree.
     */
    public function restock(int $productId, int $quantity, string $referenceType, int $referenceId, ?int $userId, string $reason): StockMovement
    {
        return DB::transaction(function () use ($productId, $quantity, $referenceType, $referenceId, $userId, $reason): StockMovement {
            $product = Product::lockForUpdate()->findOrFail($productId);
            $product->stock_quantity = (int) $product->stock_quantity + abs($quantity);
            $product->save();

            return $this->mirror($product, self::POS_REFUND, abs($quantity), $referenceType, $referenceId, $userId, $reason);
        });
    }

    /**
     * BD-08: compensate the stock a B2B order actually consumed. Driven by the ledger, not by the order status: every
     * `order_deduction` row of the order that has no compensation yet is reversed by one `order_cancellation` row that
     * points at it (`reverses_movement_id`, unique), so an order that never touched stock restores nothing and a row can
     * be reversed at most once, even under a race. Products are locked in ascending id order (same order as order
     * creation) and the call must run inside the caller's transaction so the cancellation commits or rolls back as one.
     *
     * @return int units returned to stock
     */
    public function compensateOrderDeductions(int $orderId, ?int $userId, string $reason): int
    {
        return DB::transaction(function () use ($orderId, $userId, $reason): int {
            $originals = StockMovement::query()
                ->where('type', self::ORDER_DEDUCTION)
                ->where('reference_type', 'order')
                ->where('reference_id', $orderId)
                ->where('quantity_change', '<', 0)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('stock_movements as compensation')->whereColumn('compensation.reverses_movement_id', 'stock_movements.id'))
                ->orderBy('product_id')
                ->orderBy('id')
                ->get();

            $units = 0;
            foreach ($originals as $original) {
                $quantity = abs((int) $original->quantity_change);
                $product = Product::lockForUpdate()->findOrFail($original->product_id);
                $product->stock_quantity = (int) $product->stock_quantity + $quantity;
                $product->save();

                StockMovement::create([
                    'product_id' => $product->id,
                    'type' => self::ORDER_CANCELLATION,
                    'quantity_change' => $quantity,
                    'balance_after' => (int) $product->stock_quantity,
                    'reference_type' => 'order',
                    'reference_id' => $orderId,
                    'reverses_movement_id' => $original->id,
                    'reason' => mb_substr($reason, 0, 255),
                    'user_id' => $userId,
                ]);
                $units += $quantity;
            }

            return $units;
        });
    }

    /**
     * Mirror a decrement/increment ALREADY applied to a locked product (order
     * creation, POS sale) so the ledger shows it exactly once. Call inside the
     * same transaction, after `$product->stock_quantity` was updated.
     */
    public function mirror(Product $product, string $type, int $change, string $referenceType, int $referenceId, ?int $userId = null, ?string $reason = null): StockMovement
    {
        return StockMovement::create([
            'product_id' => $product->id,
            'type' => $type,
            'quantity_change' => $change,
            'balance_after' => (int) $product->stock_quantity,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reason' => $reason,
            'user_id' => $userId,
        ]);
    }
}
