<?php

namespace App\Services;

use App\Exceptions\PosSellerNotProvisionedException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PosBuyerDetail;
use App\Models\PosDeliveryDetail;
use App\Models\PosRefund;
use App\Models\Product;
use App\Models\RoleMenuAccess;
use App\Models\SalesChannel;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Cash POS checkout: one transaction creates Order (source=pos, paid), Invoice
 * (source=pos, paid), a completed cash Payment, stock deduction + ledger rows,
 * and an audit event. It deliberately bypasses the B2B approval/credit flow,
 * which rejects POS-source orders by design.
 *
 * Money is integer cents; prices are server-authoritative (client prices are
 * ignored). Retried requests with the same idempotency key return the original
 * receipt. v1 limits: cash tender only, no discount, handover/pickup only.
 */
class PosCheckoutService
{
    public const FULFILLMENT = ['handover', 'pickup', 'delivery'];

    public function __construct(
        private readonly StockLedgerService $ledger,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @param  array{items: list<array{product_id:int, quantity:int}>, amount_received: string|int|float, fulfillment: string, buyer_outlet_id?: int|null, sales_channel_id?: int|null}  $data
     * @return array{receipt: array<string, mixed>, created: bool}
     */
    public function checkout(array $data, User $cashier, string $idempotencyKey): array
    {
        $identity = 'pos:'.$cashier->id.':'.$idempotencyKey;
        $items = $this->mergeItems($data['items']);
        $method = PaymentMethod::query()->where('code', $data['payment_method'] ?? 'cash')->firstOrFail();
        $nonCash = $method->type !== 'cash';
        $reference = $nonCash ? trim((string) ($data['verification_reference'] ?? '')) : null;
        if ($nonCash) {
            $this->assertCanVerify($cashier, $method->code, $reference);
        }
        $parts = [$items, (string) $data['amount_received'], $data['fulfillment'], $data['buyer_outlet_id'] ?? null, $data['sales_channel_id'] ?? null, $method->code, $reference, $data['delivery'] ?? null];
        // D3: walk-in identity is part of the request identity, but only when supplied so pre-existing keys still replay.
        if ($walkIn = $this->walkInIdentity($data)) {
            $parts[] = $walkIn;
        }
        $fingerprint = hash('sha256', json_encode($parts));

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(fn () => $this->run($data, $items, $cashier, $identity, $fingerprint, $method, $reference));
            } catch (QueryException $exception) {
                $existing = Order::where('idempotency_key', $identity)->first();
                if ($existing) {
                    // A concurrent twin won the unique-key race. Replaying its receipt is only correct for an identical
                    // request; a different payload under the same key is a conflict, exactly as in run().
                    if ($existing->idempotency_payload_hash !== $fingerprint) {
                        throw ValidationException::withMessages(['idempotency_key' => 'Kunci idempotensi sudah dipakai untuk transaksi lain.']);
                    }

                    return ['receipt' => $this->receipt($existing), 'created' => false];
                }
                if ($attempt === 2) {
                    $this->auditNonCashFailure($nonCash, $cashier, $method->code, $reference, $data, 'database_error');
                    throw $exception;
                }
                usleep(10000 * ($attempt + 1));
            } catch (\Throwable $failure) {
                // Funds may already have been received externally: leave a traceable exception record
                // (after the rollback) for operations to reconcile. Nothing here claims a refund.
                $this->auditNonCashFailure($nonCash, $cashier, $method->code, $reference, $data, $failure instanceof ValidationException ? 'validation:'.implode('|', array_keys($failure->errors())) : class_basename($failure));
                throw $failure;
            }
        }

        throw new RuntimeException('Unable to complete POS checkout.');
    }

    /** @return array<string, mixed> */
    public function receiptFor(int $orderId): array
    {
        return $this->receipt(Order::where('source', Order::SOURCE_POS)->findOrFail($orderId));
    }

    /**
     * @param  array<int, int>  $items  product_id => quantity
     * @return array{receipt: array<string, mixed>, created: bool}
     */
    private function run(array $data, array $items, User $cashier, string $identity, string $fingerprint, PaymentMethod $method, ?string $reference): array
    {
        $existing = Order::where('idempotency_key', $identity)->lockForUpdate()->first();
        if ($existing) {
            if ($existing->idempotency_payload_hash !== $fingerprint) {
                throw ValidationException::withMessages(['idempotency_key' => 'Kunci idempotensi sudah dipakai untuk transaksi lain.']);
            }

            return ['receipt' => $this->receipt($existing), 'created' => false];
        }

        $seller = Outlet::query()->posSeller()->first();
        if (! $seller) {
            throw new PosSellerNotProvisionedException('Technical POS seller is not provisioned (php artisan pos:provision-seller).');
        }
        $channel = $this->resolveChannel($data['sales_channel_id'] ?? null);
        $buyer = $this->resolveBuyer($data['buyer_outlet_id'] ?? null);

        // Lock products in id order (stable lock ordering) and price them from the database.
        ksort($items);
        $products = Product::query()->whereIn('id', array_keys($items))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $totalCents = 0;
        $lines = [];
        foreach ($items as $productId => $quantity) {
            $product = $products->get($productId);
            if (! $product || ! Product::query()->purchasable()->whereKey($productId)->exists()) {
                throw ValidationException::withMessages(['items' => 'Produk tidak tersedia: '.($product?->name ?? "#{$productId}")]);
            }
            if ((int) $product->stock_quantity < $quantity) {
                throw ValidationException::withMessages(['items' => "Stok {$product->name} tidak mencukupi (sisa {$product->stock_quantity})."]);
            }
            $unitCents = $this->toCents($product->price);
            $totalCents += $unitCents * $quantity;
            $lines[] = [$product, $quantity, $unitCents];
        }

        // POS-2A: the fee is server-side configuration only (never a client value), frozen on the order below.
        $subtotalCents = $totalCents;
        $deliveryFeeCents = 0;
        $feeMode = null;
        if ($data['fulfillment'] === 'delivery') {
            ['mode' => $feeMode, 'cents' => $deliveryFeeCents] = app(SettingsService::class)->posDeliveryFee();
            $totalCents += $deliveryFeeCents;
        }

        $receivedCents = $this->toCents($data['amount_received']);
        if ($method->type !== 'cash') {
            // D6: the verified amount must equal the authoritative server total. No change, no partial.
            if ($receivedCents !== $totalCents) {
                throw ValidationException::withMessages(['amount_received' => 'Nominal yang diverifikasi harus sama dengan total transaksi (server).']);
            }
            $duplicate = Payment::query()->where('payment_method', $method->code)->where('verification_reference', $reference)
                ->whereIn('status', [Payment::STATUS_VERIFIED, Payment::STATUS_PENDING])->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['verification_reference' => 'Referensi verifikasi ini sudah dipakai pada pembayaran lain.']);
            }
        }
        if ($receivedCents < $totalCents) {
            throw ValidationException::withMessages(['amount_received' => 'Uang diterima kurang dari total belanja.']);
        }

        $total = $this->fromCents($totalCents);
        $order = new Order([
            'order_id' => Order::generateUniqueOrderId(),
            'outlet_id' => $seller->id,
            'status' => 'Paid',
            'total_amount' => $total,
            'paid_amount' => $total,
            'commission_percentage' => 0,
            'idempotency_key' => $identity,
            'idempotency_payload_hash' => $fingerprint,
            'discount_amount' => 0,
        ]);
        $order->forceFill([
            'source' => Order::SOURCE_POS,
            'sales_channel_id' => $channel->id,
            'pos_buyer_outlet_id' => $buyer?->id,
            'fulfillment_method' => $data['fulfillment'],
        ])->save();

        if ($walkIn = $this->walkInIdentity($data)) {
            PosBuyerDetail::create(['order_id' => $order->id, 'walk_in_name' => $walkIn['name'], 'walk_in_phone' => $walkIn['phone']]);
        }

        if ($data['fulfillment'] === 'delivery') {
            $delivery = $data['delivery'];
            PosDeliveryDetail::create([
                'order_id' => $order->id, 'recipient_name' => trim($delivery['recipient_name']), 'phone' => trim($delivery['phone']),
                'address' => trim($delivery['address']), 'notes' => isset($delivery['notes']) ? trim((string) $delivery['notes']) ?: null : null,
                'scheduled_for' => $delivery['scheduled_for'] ?? null, 'delivery_fee' => $this->fromCents($deliveryFeeCents), 'fee_mode' => $feeMode,
            ]);
        }

        foreach ($lines as [$product, $quantity, $unitCents]) {
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_name_snapshot' => $product->name,
                'quantity' => $quantity,
                'unit_price' => $this->fromCents($unitCents),
                'subtotal' => $this->fromCents($unitCents * $quantity),
            ]);
            $product->stock_quantity = (int) $product->stock_quantity - $quantity;
            $product->save();
            $this->ledger->mirror($product, StockLedgerService::POS_SALE, -$quantity, 'order', $order->id, $cashier->id, 'Penjualan POS '.$order->order_id);
        }

        $today = now()->toDateString();
        $invoice = new Invoice([
            'order_id' => $order->id,
            'outlet_id' => $seller->id,
            'invoice_number' => 'POS-'.now()->format('Ymd').'-'.$order->id,
            'issue_date' => $today,
            'due_date' => $today,
            'total_amount' => $total,
            'paid_amount' => $total,
            'balance_amount' => 0,
            'status' => Invoice::PAID,
        ]);
        $invoice->forceFill(['source' => Order::SOURCE_POS])->save();

        Payment::create([
            'order_id' => $order->id,
            'outlet_id' => $seller->id,
            'amount' => $total,
            'payment_method' => $method->code,
            'status' => 'completed',
            'idempotency_key' => substr(hash('sha256', $identity), 0, 64),
            'receipt_reference' => $invoice->invoice_number,
            'recorded_by' => $cashier->id,
            // Cash is the cashier's own count; non-cash is attested by the authorized checkout actor (D6).
            'verification_source' => $method->type === 'cash' ? Payment::SOURCE_TRUSTED_CASH : 'pos_attested',
            'verified_by' => $method->type === 'cash' ? null : $cashier->id,
            'verified_at' => now(),
            'verification_reference' => $reference,
        ]);

        OrderStatusHistory::create(['order_id' => $order->id, 'status' => 'Paid', 'notes' => 'POS cash checkout']);
        $this->audit->record('pos.checkout', 'order', $order->id, [
            'order_id' => $order->order_id, 'invoice_number' => $invoice->invoice_number, 'total' => $total,
            'items' => count($lines), 'fulfillment' => $data['fulfillment'], 'channel' => $channel->code,
            // Personal data (walk-in name/phone) is deliberately not copied into the audit payload.
            'buyer_type' => $buyer ? 'outlet' : 'walk_in', 'walk_in_identity_captured' => $walkIn !== null,
            'payment_method' => $method->code, 'verification_reference' => $reference,
            'delivery_fee' => $this->fromCents($deliveryFeeCents), 'subtotal' => $this->fromCents($subtotalCents),
        ], 'success', $cashier->id);

        return ['receipt' => $this->receipt($order, $this->fromCents($receivedCents)), 'created' => true];
    }

    /** @return array<string, mixed> */
    private function receipt(Order $order, ?string $received = null): array
    {
        $order->load(['items', 'outlet']);
        $invoice = Invoice::where('order_id', $order->id)->first();
        $buyer = $order->pos_buyer_outlet_id ? Outlet::find($order->pos_buyer_outlet_id) : null;
        $channel = $order->sales_channel_id ? SalesChannel::find($order->sales_channel_id) : null;
        $total = (string) $order->total_amount;
        $payment = Payment::where('order_id', $order->id)->first();
        $received ??= $total;
        $detail = PosDeliveryDetail::where('order_id', $order->id)->first();

        return [
            'order_id' => $order->order_id,
            'order_pk' => $order->id,
            'invoice_number' => $invoice?->invoice_number,
            'invoice_status' => $invoice?->status,
            'paid_at' => $order->created_at?->toIso8601String(),
            'sales_channel' => $channel ? ['id' => $channel->id, 'code' => $channel->code, 'name' => $channel->name] : null,
            'buyer' => $this->buyerSummary($order, $buyer),
            'fulfillment' => $order->fulfillment_method,
            'payment_method' => $payment?->payment_method ?? 'cash',
            'verification_reference' => $payment?->verification_reference,
            'refund' => $this->refundSummary($order),
            'items' => $order->items->map(fn (OrderItem $item) => [
                'order_item_id' => $item->id, 'product_id' => $item->product_id, 'name' => $item->product_name_snapshot,
                'quantity' => $item->quantity, 'unit_price' => (string) $item->unit_price, 'subtotal' => (string) $item->subtotal,
            ])->values()->all(),
            'subtotal' => $this->fromCents($order->items->sum(fn (OrderItem $item) => $this->toCents($item->subtotal))),
            'delivery_fee' => $detail ? (string) $detail->delivery_fee : '0.00',
            'delivery' => $this->deliverySummary($order, $detail),
            'total' => $total,
            'amount_received' => $received,
            'change' => $this->fromCents(max(0, $this->toCents($received) - $this->toCents($total))),
        ];
    }

    /**
     * @param  list<array{product_id:int, quantity:int}>  $items
     * @return array<int, int>
     */
    private function mergeItems(array $items): array
    {
        $merged = [];
        foreach ($items as $item) {
            $merged[(int) $item['product_id']] = ($merged[(int) $item['product_id']] ?? 0) + (int) $item['quantity'];
        }

        return $merged;
    }

    private function resolveChannel(?int $channelId): SalesChannel
    {
        $channel = $channelId
            ? SalesChannel::find($channelId)
            : SalesChannel::where('code', 'POS-PUSAT')->first();
        if (! $channel || ! $channel->is_active) {
            throw ValidationException::withMessages(['sales_channel_id' => 'Sales channel tidak tersedia atau tidak aktif.']);
        }

        return $channel;
    }

    private function resolveBuyer(?int $outletId): ?Outlet
    {
        if ($outletId === null) {
            return null;
        }
        $buyer = Outlet::query()->nonTechnical()->find($outletId);
        if (! $buyer) {
            throw ValidationException::withMessages(['buyer_outlet_id' => 'Outlet pembeli tidak valid.']);
        }

        return $buyer;
    }

    /** @return array{name: string, phone: string|null}|null Normalized optional walk-in identity, or null when none was given. */
    private function walkInIdentity(array $data): ?array
    {
        $clean = fn (mixed $value): ?string => ($value = trim((string) $value)) === '' ? null : $value;
        $name = $clean($data['walk_in_name'] ?? null);
        $phone = $clean($data['walk_in_phone'] ?? null);

        return $name === null && $phone === null ? null : ['name' => $name, 'phone' => $phone];
    }

    /** @return array<string, mixed> */
    private function buyerSummary(Order $order, ?Outlet $buyer): array
    {
        if ($buyer) {
            return ['id' => $buyer->id, 'name' => $buyer->name, 'type' => 'outlet'];
        }
        $detail = PosBuyerDetail::where('order_id', $order->id)->first();

        return ['name' => $detail?->walk_in_name ?? 'Walk-in', 'phone' => $detail?->walk_in_phone, 'type' => 'walk_in'];
    }

    /** @return array<string, mixed>|null */
    private function deliverySummary(Order $order, ?PosDeliveryDetail $detail): ?array
    {
        return $detail ? app(PosDeliveryService::class)->summary($order, $detail) : null;
    }

    /** @return array<string, mixed>|null */
    private function refundSummary(Order $order): ?array
    {
        $refund = PosRefund::with(['items', 'refundedBy:id,name'])->where('order_id', $order->id)->first();
        if (! $refund) {
            return null;
        }
        $names = $order->items->keyBy('id');

        return [
            'id' => $refund->id,
            'amount' => (string) $refund->amount,
            'payment_method' => $refund->payment_method,
            'reason' => $refund->reason,
            'reference' => $refund->reference,
            'refunded_at' => $refund->created_at?->toIso8601String(),
            'refunded_by' => $refund->refundedBy?->name,
            // The system records the refund; returning the money itself is done and confirmed outside it.
            'funds_returned_outside_system' => true,
            'items' => $refund->items->map(fn ($item) => [
                'name' => $names->get($item->order_item_id)?->product_name_snapshot,
                'quantity_sold' => $item->quantity_sold,
                'quantity_restocked' => $item->quantity_restocked,
            ])->values()->all(),
        ];
    }

    /** D6: only an actor holding `kasir_verify` (edit) may attest a non-cash payment. Denials are audited. */
    private function assertCanVerify(User $cashier, string $method, ?string $reference): void
    {
        $level = RoleMenuAccess::query()->where('role', $cashier->role)->where('menu_key', 'kasir_verify')->value('level') ?? RoleMenuAccess::LEVEL_NONE;
        if (RoleMenuAccess::rank($level) < RoleMenuAccess::rank(RoleMenuAccess::LEVEL_EDIT)) {
            $this->audit->record('pos.noncash_verify_denied', 'payment_method', $method, ['verification_reference' => $reference, 'reason' => 'missing_kasir_verify'], 'failure', $cashier->id);
            abort(403, 'Verifikasi pembayaran non-tunai memerlukan izin kasir_verify.');
        }
    }

    /** @param array<string, mixed> $data */
    private function auditNonCashFailure(bool $nonCash, User $cashier, string $method, ?string $reference, array $data, string $reason): void
    {
        if (! $nonCash) {
            return;
        }
        $this->audit->record('pos.noncash_checkout_failed', 'payment_method', $method, [
            'verification_reference' => $reference, 'amount_received' => (string) ($data['amount_received'] ?? ''), 'reason' => $reason,
            'note' => 'Verified funds may have been received externally; reconcile manually. No refund was issued.',
        ], 'failure', $cashier->id);
    }

    private function toCents(mixed $amount): int
    {
        $normalized = trim((string) $amount);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $normalized, $m)) {
            throw ValidationException::withMessages(['amount_received' => 'Nilai uang harus maksimal dua desimal.']);
        }

        return ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    private function fromCents(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
