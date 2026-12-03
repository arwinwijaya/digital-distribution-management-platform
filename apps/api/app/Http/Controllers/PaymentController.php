<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReasonedPaymentActionRequest;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Requests\VerifyPaymentRequest;
use App\Models\Order;
use App\Models\Payment;
use App\Services\FinanceAuthorizationService;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly FinanceAuthorizationService $authorization,
    ) {
    }

    public function store(StorePaymentRequest $request): JsonResponse
    {
        $result = $this->paymentService->record($request->validated(), $request->user());
        $payment = $result['payment']->load('order');

        return response()->json([
            'status' => 'success',
            'data' => $this->formatPayment($payment),
        ], $result['created'] ? 201 : 200);
    }

    /** Verify a pending payment (permission `payments_verify`; recorder is blocked: maker-checker). */
    public function verify(VerifyPaymentRequest $request, int $id): JsonResponse
    {
        $result = $this->paymentService->verify($id, $request->user(), $request->validated('verification_reference'));

        return response()->json(['status' => 'success', 'data' => $this->formatPayment($result['payment']->refresh())], 200);
    }

    /** Reject a pending payment with a mandatory reason. The record is kept; balances are untouched. */
    public function reject(ReasonedPaymentActionRequest $request, int $id): JsonResponse
    {
        $result = $this->paymentService->reject($id, $request->user(), $request->validated('reason'));

        return response()->json(['status' => 'success', 'data' => $this->formatPayment($result['payment']->refresh())], 200);
    }

    /** Reverse an effective payment (permission `payments_reverse`). A correction, not a refund. */
    public function reverse(ReasonedPaymentActionRequest $request, int $id): JsonResponse
    {
        $result = $this->paymentService->reverse($id, $request->user(), $request->validated('reason'), $request->validated('idempotency_key'));

        return response()->json(['status' => 'success', 'data' => $this->formatPayment($result['payment']->refresh())], $result['replayed'] ? 200 : 201);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        // platform_owner is a superset of admin (FinanceAuthorizationService::isAdminOrOwner; worktree spec: /payments -> admin, finance, platform_owner).
        $isAdmin = $this->authorization->isAdminOrOwner($user);
        $isFinance = $this->authorization->isFinance($user);
        $isOutlet = $this->authorization->hasCurrentRole($user, 'outlet');
        if (!$isAdmin && !$isFinance && !$isOutlet) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized.'], 403);
        }

        $validator = Validator::make($request->query(), [
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $page = (int) $request->query('page', 1);
        $limit = (int) $request->query('limit', 25);
        // POS payments belong to the POS ledger; scope before count/pagination.
        $query = Payment::with('order')
            ->whereHas('order', fn ($order) => $order->where('source', Order::SOURCE_B2B))
            ->orderByDesc('created_at')->orderByDesc('id');
        if (!$isAdmin && !$isFinance) {
            $outlet = $user->outlet;
            if (!$outlet) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized.'], 403);
            }
            $query->where('outlet_id', $outlet->id);
        }

        $total = (clone $query)->count();
        $rows = $query
            ->offset(($page - 1) * $limit)
            ->limit($limit + 1)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $rows->take($limit)->values()->map(fn (Payment $payment) => $this->formatPayment($payment)),
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'has_more' => $rows->count() > $limit,
            ],
        ]);
    }

    private function formatPayment(Payment $payment): array
    {
        $payment->loadMissing('order.items.product', 'reversal');
        $order = $payment->order;
        $paidCents = $this->moneyToCents($order->paid_amount);
        $totalCents = $this->moneyToCents($order->total_amount);

        return [
            'id' => $payment->id,
            'order_id' => $payment->order_id,
            'outlet_id' => $payment->outlet_id,
            'amount' => $payment->amount,
            'payment_method' => $payment->payment_method,
            'status' => $payment->status,
            'receipt_reference' => $payment->receipt_reference,
            'idempotency_key' => $payment->idempotency_key,
            // Lifecycle (B2B). `completed` = financially effective; null source = applied before the lifecycle existed.
            'recorded_by' => $payment->recorded_by,
            'verification_source' => $payment->verification_source,
            'verified_by' => $payment->verified_by,
            'verified_at' => $payment->verified_at,
            'verification_reference' => $payment->verification_reference,
            'rejected_by' => $payment->rejected_by,
            'rejected_at' => $payment->rejected_at,
            'rejection_reason' => $payment->rejection_reason,
            'reversal' => $payment->reversal ? [
                'reason' => $payment->reversal->reason,
                'reversed_by' => $payment->reversal->reversed_by,
                'reversed_at' => $payment->reversal->created_at,
                'invoice_balance_before' => $payment->reversal->invoice_balance_before,
                'invoice_balance_after' => $payment->reversal->invoice_balance_after,
            ] : null,
            'order' => [
                'id' => $order->id,
                'order_id' => $order->order_id,
                'total_amount' => $order->total_amount,
                'paid_amount' => $order->paid_amount,
                'outstanding_balance' => number_format(max(0, $totalCents - $paidCents) / 100, 2, '.', ''),
                'status' => $order->status,
            ],
            'receipt' => [
                'reference' => $payment->receipt_reference,
                'payment_method' => $payment->payment_method,
                'amount' => $payment->amount,
                'tax' => '0.00',
                'discount' => '0.00',
                'items' => $order->items->map(fn ($item) => [
                    'product_id' => $item->product_id,
                    'product_name' => $item->product->name ?? null,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'subtotal' => $item->subtotal,
                ])->values(),
            ],
            'created_at' => $payment->created_at,
        ];
    }

    private function moneyToCents(mixed $amount): int
    {
        $normalized = trim((string) $amount);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $normalized, $matches)) {
            throw new \InvalidArgumentException('Money values must contain at most two decimal places.');
        }

        $wholeCents = ((int) $matches[1]) * 100;
        $fractionCents = (int) str_pad($matches[2] ?? '', 2, '0');

        return $wholeCents + $fractionCents;
    }
}
