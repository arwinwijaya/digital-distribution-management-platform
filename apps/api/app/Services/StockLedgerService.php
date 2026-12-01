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
