<?php

namespace App\Services;

use App\Exceptions\PosOrderNotB2bException;
use App\Models\Delivery;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class InvoiceService
{
    public const DEFAULT_TERM_DAYS = 7;

    /**
     * Create or reuse the invoice for an order. The caller must hold the order
     * row lock; the invoice lock and unique order_id constraint make retries
     * safe even when an invoice already exists.
     */
    public function createForApprovedOrder(Order $order): Invoice
    {
        PosOrderNotB2bException::assertB2b($order);

        $existing = Invoice::query()
            ->where('order_id', $order->id)
            ->lockForUpdate()
            ->first();

        if ($existing) {
            return $existing;
        }

        $order->loadMissing('outlet');
        $issueDate = Carbon::today();
        $termDays = $order->outlet?->effectivePaymentTermDays() ?? self::DEFAULT_TERM_DAYS;
        $total = $order->total_amount;

        $invoice = Invoice::create([
            'order_id' => $order->id,
            'outlet_id' => $order->outlet_id,
            'invoice_number' => 'INV-'.$issueDate->format('Ymd').'-'.$order->id,
            'issue_date' => $issueDate->toDateString(),
            'due_date' => $issueDate->copy()->addDays($termDays)->toDateString(),
            'total_amount' => $total,
            'paid_amount' => 0,
            'balance_amount' => $total,
            'status' => Invoice::UNPAID,
        ]);
        app(\App\Services\AuditLogService::class)->record('invoice.created', 'invoice', $invoice->id, ['invoice_number' => $invoice->invoice_number, 'order_id' => $order->id, 'total' => (string) $total]);

        return $invoice;
    }

    /**
     * Cancel an unpaid invoice and its order atomically. Any payment row,
     * regardless of status or amount, permanently blocks cancellation.
     *
     * New orders have no invoice yet — they are cancelled by transitioning
     * the order status directly (no invoice row). The caller may pass a
     * cancelled order as a placeholder invoice variant is never used.
     */
    /**
     * Cancel a B2B order (BD-08). Status change, invoice cancellation, delivery closure and the compensating stock
     * movements are ONE transaction. Stock is restored only from the actual `order_deduction` ledger history, and only
     * while the goods are still in the warehouse: a delivery that started (or was delivered / failed after starting)
     * blocks the cancellation, because dispatched goods need the return workflow, not a silent restock.
     *
     * @return array{invoice: Invoice, restored_units: int}
     */
    public function cancelOrder(int $orderId, ?User $actor = null, ?string $reason = null): array
    {
        // Reject POS before the transaction locks any row.
        PosOrderNotB2bException::assertB2bId($orderId);

        return DB::transaction(function () use ($orderId, $actor, $reason): array {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            PosOrderNotB2bException::assertB2b($order);

            // New orders have no invoice row yet. Transition order directly.
            $invoice = Invoice::query()
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->first();

            if ($invoice === null) {
                if ($order->status !== 'New') {
                    throw new ConflictHttpException("The order cannot be cancelled in its current state.");
                }
                if ($order->payments()->exists()) {
                    throw new ConflictHttpException('Orders with payment rows cannot be cancelled.');
                }
                $restored = $this->releaseWarehouseGoods($order, $actor, $reason);
                $order->recordStatus('Cancelled', $this->cancellationNote('Order cancelled before invoice creation', $reason));

                // Return a transient Invoice-like placeholder that satisfies the
                // Invoice return type so callers can still format a response.
                // Using a synthetic Invoice instance without persisting it keeps
                // the OrderController contract stable and avoids changing return
                // type across the call boundary.
                $placeholder = new Invoice([
                    'order_id'     => $order->id,
                    'outlet_id'    => $order->outlet_id,
                    'status'       => Invoice::CANCELLED,
                    'total_amount' => $order->total_amount,
                    'balance_amount' => 0,
                ]);
                $placeholder->id = 0;
                $placeholder->exists = false;

                return ['invoice' => $placeholder, 'restored_units' => $restored];
            }

            if ($order->payments()->exists()) {
                throw new ConflictHttpException('Orders with payment rows cannot be cancelled.');
            }
            if (! in_array($invoice->status, [Invoice::UNPAID, Invoice::PARTIALLY_PAID], true)) {
                throw new ConflictHttpException('Only unpaid invoices can be cancelled.');
            }
            if ($order->status === 'Cancelled' || $order->status === 'Paid') {
                throw new ConflictHttpException('The order cannot be cancelled in its current state.');
            }

            $restored = $this->releaseWarehouseGoods($order, $actor, $reason);
            $invoice->update([
                'status' => Invoice::CANCELLED,
                'balance_amount' => 0,
            ]);
            $order->recordStatus('Cancelled', $this->cancellationNote('Invoice cancelled by admin', $reason));

            return ['invoice' => $invoice->fresh(), 'restored_units' => $restored];
        });
    }

    /**
     * Inside the cancellation transaction: refuse when the goods already left the warehouse, close a delivery that has
     * not started, then return the order's deducted stock through the ledger. Returns the units restored.
     */
    private function releaseWarehouseGoods(Order $order, ?User $actor, ?string $reason): int
    {
        $delivery = Delivery::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if ($order->status === 'Delivered') {
            throw new ConflictHttpException('The goods were already delivered. Use the return workflow instead of cancelling this order.');
        }
        if ($delivery !== null) {
            $dispatched = $delivery->started_at !== null || in_array($delivery->status, [Delivery::IN_PROGRESS, Delivery::DELIVERED], true);
            if ($dispatched) {
                throw new ConflictHttpException('The goods have already left the warehouse. Use the return workflow instead of cancelling this order.');
            }
            if ($delivery->status === Delivery::ASSIGNED && $actor !== null) {
                $delivery->failure_reason = 'Pesanan dibatalkan sebelum pengiriman dimulai';
                $delivery->transitionTo(Delivery::FAILED, $actor, ['failure_reason' => $delivery->failure_reason], 'Order cancelled before dispatch');
            }
        }

        return app(StockLedgerService::class)->compensateOrderDeductions(
            $order->id,
            $actor?->id,
            $this->cancellationNote('Pembatalan pesanan '.$order->order_id, $reason),
        );
    }

    private function cancellationNote(string $base, ?string $reason): string
    {
        return $reason !== null && trim($reason) !== '' ? $base.': '.trim($reason) : $base;
    }

    /** @return array<string, mixed> */
    public function format(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'order_id' => $invoice->order_id,
            'outlet_id' => $invoice->outlet_id,
            'invoice_number' => $invoice->invoice_number,
            'issue_date' => $invoice->issue_date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'total_amount' => $invoice->total_amount,
            'paid_amount' => $invoice->paid_amount,
            'balance_amount' => $invoice->balance_amount,
            'status' => $invoice->status,
            'created_at' => $invoice->created_at,
            'updated_at' => $invoice->updated_at,
        ];
    }

    /** @return array<string, mixed> */
    public function getDetail(Invoice $invoice): array
    {
        $invoice->loadMissing([
            'order.items.product',
            'outlet',
        ]);

        // Load all payments for the order without filtering by status, ordered newest first
        $payments = $invoice->order
            ? $invoice->order->payments()->orderByDesc('created_at')->orderByDesc('id')->get()
            : collect();

        $lineItems = $invoice->order
            ? $invoice->order->items->map(function ($item) {
                return [
                    'id' => $item->id,
                    'order_id' => $item->order_id,
                    'product_id' => $item->product_id,
                    // Frozen snapshot with fallback to live product name per spec
                    'product_name' => $item->product_name_snapshot ?? $item->product?->name ?? null,
                    'product_name_snapshot' => $item->product_name_snapshot,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'subtotal' => $item->subtotal,
                ];
            })->values()->all()
            : [];

        $paymentsData = $payments->map(function ($payment) {
            return [
                'id' => $payment->id,
                'order_id' => $payment->order_id,
                'outlet_id' => $payment->outlet_id,
                'amount' => $payment->amount,
                'payment_method' => $payment->payment_method,
                'status' => $payment->status,
                'created_at' => $payment->created_at,
                'updated_at' => $payment->updated_at,
            ];
        })->values()->all();

        $outletData = $invoice->outlet ? [
            'id' => $invoice->outlet->id,
            'name' => $invoice->outlet->name,
            'phone' => $invoice->outlet->phone,
            'address' => $invoice->outlet->address,
            'city' => $invoice->outlet->city,
        ] : null;

        return [
            'id' => $invoice->id,
            'order_id' => $invoice->order_id,
            'outlet_id' => $invoice->outlet_id,
            'invoice_number' => $invoice->invoice_number,
            'issue_date' => $invoice->issue_date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'total_amount' => $invoice->total_amount,
            'paid_amount' => $invoice->paid_amount,
            'balance_amount' => $invoice->balance_amount,
            'status' => $invoice->status,
            'is_overdue' => $this->isOverdue($invoice),
            'overdue' => $this->isOverdue($invoice),
            'created_at' => $invoice->created_at,
            'updated_at' => $invoice->updated_at,
            'outlet' => $outletData,
            'line_items' => $lineItems,
            'items' => $lineItems,
            'payments' => $paymentsData,
            'payment_history' => $paymentsData,
        ];
    }

    private function isOverdue(Invoice $invoice): bool
    {
        if ($invoice->due_date === null) {
            return false;
        }
        $balance = (float) $invoice->balance_amount;
        if ($balance <= 0) {
            return false;
        }
        return $invoice->due_date->isPast() && $invoice->due_date->toDateString() < Carbon::today()->toDateString();
    }
}
