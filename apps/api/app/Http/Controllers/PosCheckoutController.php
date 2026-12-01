<?php

namespace App\Http\Controllers;

use App\Exceptions\PosSellerNotProvisionedException;
use App\Http\Requests\PosCheckoutRequest;
use App\Http\Requests\PosRefundRequest;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PaymentMethod;
use App\Models\RoleMenuAccess;
use App\Models\SalesChannel;
use App\Services\PosCheckoutService;
use App\Services\PosDeliveryService;
use App\Services\PosRefundService;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Cash POS checkout, receipt lookup and history. Gated by rbac:kasir and POS_WRITES_ENABLED. */
class PosCheckoutController extends Controller
{
    public function __construct(private readonly PosCheckoutService $checkout) {}

    public function store(PosCheckoutRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $result = $this->checkout->checkout($data, $request->user(), $data['idempotency_key']);
        } catch (PosSellerNotProvisionedException) {
            return response()->json(['status' => 'error', 'code' => 'pos_seller_not_provisioned', 'message' => 'Penjual teknis POS belum disiapkan.'], 503);
        }

        return response()->json(['status' => 'success', 'data' => $result['receipt']], $result['created'] ? 201 : 200);
    }

    /** Full refund of a paid POS transaction (D7/D8). `kasir_refund:edit`; reason and reference required. */
    public function refund(PosRefundRequest $request, int $id, PosRefundService $refunds): JsonResponse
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
                'delivery_status' => $order->fulfillment_method === 'delivery' ? (Delivery::where('order_id', $order->id)->value('status') ?? PosDeliveryService::AWAITING_DRIVER) : null,
            ])->values(),
            'meta' => ['page' => $page->currentPage(), 'limit' => $limit, 'total' => $page->total(), 'has_more' => $page->hasMorePages()],
        ]);
    }

    /** @return array{mode: string, fee: string|null} Server-side delivery fee setting; mode `unconfigured` disables delivery. */
    private function deliveryOption(): array
    {
        $all = app(SettingsService::class)->all();
        $mode = $all['pos_delivery_fee_mode'];

        return ['mode' => $mode, 'fee' => $mode === 'fixed' ? number_format((float) $all['pos_delivery_fee_amount'], 2, '.', '') : ($mode === 'free' ? '0.00' : null)];
    }

    /** Selectors for the cashier: active sales channels and non-technical outlets, plus write availability. */
    public function options(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => [
            'writes_enabled' => (bool) config('pos.writes_enabled', false),
            'settings' => app(SettingsService::class)->all(),
            'payment_methods' => PaymentMethod::where('is_active', true)->orderBy('id')->get(['code', 'name', 'type']),
            'can_refund' => RoleMenuAccess::rank(RoleMenuAccess::query()->where('role', request()->user()->role)->where('menu_key', 'kasir_refund')->value('level') ?? 'none') >= RoleMenuAccess::rank('edit'),
            'can_verify_noncash' => RoleMenuAccess::rank(RoleMenuAccess::query()->where('role', request()->user()->role)->where('menu_key', 'kasir_verify')->value('level') ?? 'none') >= RoleMenuAccess::rank('edit'),
            'seller_provisioned' => Outlet::query()->posSeller()->exists(),
            'delivery' => $this->deliveryOption(),
            'sales_channels' => SalesChannel::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'type']),
            'outlets' => Outlet::query()->nonTechnical()->active()->orderBy('name')->limit(500)->get(['id', 'name']),
        ]]);
    }
}
