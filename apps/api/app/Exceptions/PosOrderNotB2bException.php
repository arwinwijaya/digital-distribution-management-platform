<?php

namespace App\Exceptions;

use App\Models\Order;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A B2B lifecycle path was asked to handle an order that does not belong to
 * the B2B ledger (for example a POS counter sale).
 *
 * Contract: HTTP 409 with the stable machine code `b2b_order_required`.
 * Guards run before any lock or write so the rejected call leaves the order,
 * invoice, payment and stock ledgers untouched.
 */
class PosOrderNotB2bException extends RuntimeException
{
    public const CODE = 'b2b_order_required';

    public function __construct()
    {
        parent::__construct('This order is not a B2B order and cannot be changed through the B2B workflow.');
    }

    /** Reject a loaded order unless it is on the B2B ledger. */
    public static function assertB2b(Order $order): void
    {
        if (self::isForeignSource($order->source)) {
            throw new self();
        }
    }

    /**
     * Reject by order key with a cheap unlocked read. Unknown ids pass so the
     * caller keeps its own not-found behavior.
     */
    public static function assertB2bId(int|string|null $orderId): void
    {
        if ($orderId === null) {
            return;
        }

        if (self::isForeignSource(Order::query()->whereKey($orderId)->value('source'))) {
            throw new self();
        }
    }

    /** Fail closed: any known non-B2B source is rejected. */
    private static function isForeignSource(mixed $source): bool
    {
        return $source !== null && $source !== Order::SOURCE_B2B;
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => self::CODE,
            'message' => $this->getMessage(),
        ], 409);
    }
}
