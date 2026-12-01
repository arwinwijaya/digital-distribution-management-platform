<?php

namespace App\Http\Controllers;

use App\Http\Requests\PosCheckoutRequest;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\SalesChannel;
use App\Services\PosCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** Cash POS checkout, receipt lookup and history. Gated by rbac:kasir and POS_WRITES_ENABLED. */
class PosCheckoutController extends Controller
{
    public function __construct(private readonly PosCheckoutService $checkout) {}

    public function store(PosCheckoutRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $result = $this->checkout->checkout($data, $request->user(), $data['idempotency_key']);
        } catch (\App\Exceptions\PosSellerNotProvisionedException) {
            return response()->json(['status' => 'error', 'code' => 'pos_seller_not_provisioned', 'message' => 'Penjual teknis POS belum disiapkan.'], 503);
        }

        return response()->json(['status' => 'success', 'data' => $result['receipt']], $result['created'] ? 201 : 200);
    }

    /** Full refund of a paid POS transaction (D7/D8). `kasir_refund:edit`; reason and reference required. */
    public function refund(\App\Http\Requests\PosRefundRequest $request, int $id, \App\Services\PosRefundService $refunds): JsonResponse
    {
        $result = $refunds->refund($id, $request->validated(), $request->user());

        return response()->json(['status' => 'success', 'data' => $result['receipt']], $result['replayed'] ? 200 : 201);
    }

    public function receipt(int $id): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $this->checkout->receiptFor($id)]);
    }

    /** Recent POS transactions (read-only; stays available when writes are disabled). */
    public function history(Request $request): JsonResponse
    {
        $limit = min(max((int) $request->query('limit', 20), 1), 100);
        $page = Order::query()->where('source', Order::SOURCE_POS)->withExists(['posRefund as refunded'])->orderByDesc('id')->paginate($limit);

        return response()->json([
            'status' => 'success',
            'data' => collect($page->items())->map(fn (Order $order) => [
                'id' => $order->id, 'order_id' => $order->order_id, 'total' => (string) $order->total_amount,
                'status' => $order->status, 'fulfillment' => $order->fulfillment_method, 'created_at' => $order->created_at?->toIso8601String(),
                'refunded' => (bool) $order->refunded,
            ])->values(),
            'meta' => ['page' => $page->currentPage(), 'limit' => $limit, 'total' => $page->total(), 'has_more' => $page->hasMorePages()],
        ]);
    }

    /** Selectors for the cashier: active sales channels and non-technical outlets, plus write availability. */
    public function options(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => [
            'writes_enabled' => (bool) config('pos.writes_enabled', false),
            'settings' => app(\App\Services\SettingsService::class)->all(),
            'payment_methods' => \App\Models\PaymentMethod::where('is_active', true)->orderBy('id')->get(['code', 'name', 'type']),
            'can_refund' => \App\Models\RoleMenuAccess::rank(\App\Models\RoleMenuAccess::query()->where('role', request()->user()->role)->where('menu_key', 'kasir_refund')->value('level') ?? 'none') >= \App\Models\RoleMenuAccess::rank('edit'),
            'can_verify_noncash' => \App\Models\RoleMenuAccess::rank(\App\Models\RoleMenuAccess::query()->where('role', request()->user()->role)->where('menu_key', 'kasir_verify')->value('level') ?? 'none') >= \App\Models\RoleMenuAccess::rank('edit'),
            'seller_provisioned' => Outlet::query()->posSeller()->exists(),
            'sales_channels' => SalesChannel::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'type']),
            'outlets' => Outlet::query()->nonTechnical()->active()->orderBy('name')->limit(500)->get(['id', 'name']),
        ]]);
    }
}
