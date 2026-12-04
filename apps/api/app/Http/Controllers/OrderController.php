<?php

namespace App\Http\Controllers;

use App\Exceptions\PosOrderNotB2bException;
use App\Http\Requests\StoreOrderRequest;
use App\Models\Order;
use App\Models\RoleMenuAccess;
use App\Models\User;
use App\Services\FinanceAuthorizationService;
use App\Services\InvoiceService;
use App\Services\OrderCreationService;
use App\Services\WhatsAppService;
use App\Http\Requests\CancelOrderRequest;
use App\Support\ConcurrencyTestBarrier;
use App\Support\ListQuery;
use App\Support\OrderFormatter;
use App\Support\OrderListFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    private const SORT_ALLOWLIST = ['created_at', 'updated_at', 'order_id', 'status', 'total_amount', 'id'];

    public function __construct(
        private readonly OrderCreationService $orderCreationService,
        private readonly WhatsAppService $whatsappService,
        private readonly InvoiceService $invoiceService,
    ) {}

    /**
     * Create an order atomically. The effective request identity is always
     * persisted in the unique idempotency_key column: an explicit key is
     * namespaced to the outlet, while a missing key was derived from the
     * canonical payload by StoreOrderRequest.
     */
    public function store(StoreOrderRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $outlet = $request->user()->outlet;
        $requestIdentity = $this->requestIdentity($outlet->id, $validated['idempotency_key']);
        $result = $this->orderCreationService->create($validated, $outlet, $requestIdentity);
        $result['order']->load('items.product');

        return response()->json([
            'status' => 'success',
            'data' => $this->formatOrderResponse($result['order']),
        ], $result['created'] ? 201 : 200);
    }

    private function requestIdentity(int $outletId, string $clientIdentity): string
    {
        return hash('sha256', json_encode([
            'outlet_id' => $outletId,
            'request_identity' => $clientIdentity,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * List orders for administrators or the authenticated outlet. Admins are
     * not required to have an outlet; outlet lists use the token's outlet.
     *
     * Pagination: limit (default 100, max 100), cursor (offset).
     * Default order: created_at DESC (nulls last) + id DESC tiebreak.
     * Response contract: { status, data: [], meta: { has_more, limit, cursor, total } }
     */
    public function index(Request $request): JsonResponse
    {
        $guard = $this->indexGuard($request);
        if ($guard instanceof JsonResponse) {
            return $guard;
        }

        // For outlet users, silently override any client-supplied outlet_id from the token
        // before validation so that tampering with outlet_id does not trigger 422 or IDOR leaks.
        if ($request->user()->isOutlet()) {
            $request->query->set('outlet_id', (string) $request->user()->outlet->id);
        }

        // Validate the additive filter contract BEFORE any query construction
        // so an invalid request can never fall back to a broadened/unfiltered query.
        $filters = app(OrderListFilters::class)->resolve($request);
        if ($filters['errors'] !== []) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $filters['errors'],
            ], 422);
        }

        $list = $this->buildOrderList($request, $filters['filters']);
        if ($request->boolean('include_channel')) {
            $list['orders'] = $this->withSalesChannels($list['orders']);
        }

        return response()->json([
            'status' => 'success',
            'data' => $list['orders'],
            'meta' => $list['meta'],
        ]);
    }

    /**
     * Additive and opt-in so the default list contract is untouched. One query for the channel ids, one for the
     * channels (no per-row lookups).
     *
     * @param  iterable<int, array<string, mixed>>  $orders
     * @return list<array<string, mixed>>
     */
    private function withSalesChannels(iterable $orders): array
    {
        $rows = collect($orders)->map(fn ($order) => is_array($order) ? $order : (array) $order)->values();
        $channelByOrder = Order::query()->whereIn('id', $rows->pluck('id'))->pluck('sales_channel_id', 'id');
        $channels = \App\Models\SalesChannel::query()->whereIn('id', $channelByOrder->filter()->unique())->get(['id', 'code', 'name'])->keyBy('id');

        return $rows->map(function (array $order) use ($channelByOrder, $channels): array {
            $channel = $channels->get($channelByOrder->get($order['id']));
            $order['sales_channel'] = $channel ? ['id' => $channel->id, 'code' => $channel->code, 'name' => $channel->name] : null;

            return $order;
        })->all();
    }

    private function indexGuard(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if ($user->isAdminOrOwner()) {
            return null;
        }

        if ($user->isOutlet()) {
            if ($user->outlet) {
                return null;
            }

            return response()->json([
                'status' => 'error',
                'message' => 'The authenticated user is not associated with an outlet.',
            ], 403);
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Unauthorized. Only admins can list orders.',
        ], 403);
    }

    /** @param array<string,mixed> $filters */
    private function buildOrderList(Request $request, array $filters): array
    {
        [$limit, $cursor] = $this->listLimitAndCursor($request);
        [$sort, $direction] = $this->listSorting($request);
        // POS rows never appear in the generic list; scope before count/pagination.
        $query = Order::query()->where('source', Order::SOURCE_B2B)->with(['items.product']);
        app(OrderListFilters::class)->apply($query, $filters);
        $meta = array_merge(['limit' => $limit, 'cursor' => $cursor], ListQuery::meta((clone $query)->count()));
        $raw = $this->fetchOrderPage($query, $sort, $direction, $limit, $cursor);

        return [
            'orders' => $raw->take($limit)->map(fn (Order $row) => $this->formatOrderResponse($row)),
            'meta' => array_merge(['has_more' => $raw->count() > $limit], $meta),
        ];
    }

    /** @return array{0:int,1:int} */
    private function listLimitAndCursor(Request $request): array
    {
        $limit = min(max((int) $request->query('limit', 100), 1), 100);

        return [$limit, ListQuery::offset((int) ListQuery::scalarString($request, 'cursor', '0'), $limit)];
    }

    /** @return array{0:string,1:string} */
    private function listSorting(Request $request): array
    {
        return ListQuery::resolveSort(
            self::SORT_ALLOWLIST, ListQuery::scalarString($request, 'sort', ''),
            ListQuery::scalarString($request, 'order', 'desc'), 'created_at', 'desc',
        );
    }

    private function fetchOrderPage(Builder $query, string $sort, string $direction, int $limit, int $cursor): mixed
    {
        return $query->orderByRaw(ListQuery::rawOrder($sort, $direction))->limit($limit + 1)->offset($cursor)->get();
    }

    /**
     * Get an order. Outlet users can only see orders belonging to their outlet;
     * admins can view any order without dereferencing an outlet relation.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $query = Order::with(['items.product', 'statusHistory']);
        $user = $request->user();

        // POS orders are served only to Kasir history readers (S10 Rule 10.1).
        // Additive: the B2B ownership scoping below is untouched.
        if (Order::query()->whereKey($id)->value('source') === Order::SOURCE_POS) {
            return $this->showPosOrder($user, $id);
        }

        if (! $user->isAdminOrOwner()) {
            $outlet = $user->outlet;
            if (! $outlet) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'The authenticated user is not associated with an outlet.',
                ], 403);
            }
            $query->where('outlet_id', $outlet->id);
        }

        $order = $query->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => $this->formatOrderResponse($order, true),
        ]);
    }

    private function showPosOrder(User $user, int $id): JsonResponse
    {
        $level = RoleMenuAccess::query()
            ->where('role', $user->role)->where('menu_key', 'kasir')->value('level') ?? RoleMenuAccess::LEVEL_NONE;
        if (RoleMenuAccess::rank($level) < RoleMenuAccess::rank(RoleMenuAccess::LEVEL_READ)) {
            // Do not reveal that a POS record exists to users without kasir:read.
            abort(404);
        }
        $order = Order::with(['items.product', 'statusHistory'])->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => $this->formatOrderResponse($order, true),
        ]);
    }

    /**
     * Approve an order (admin only, transitions New -> Confirmed).
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        if (! app(FinanceAuthorizationService::class)->canManage($user, 'admin_orders')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized. Only admins can approve orders.',
            ], 403);
        }

        // Reject POS before the transaction takes any row lock or writes.
        PosOrderNotB2bException::assertB2bId($id);

        [$order, $approved] = $this->runApprovalTransaction($id);
        if ($approved) {
            app(\App\Services\AuditLogService::class)->record('order.approved', 'order', $order->id, ['order_id' => $order->order_id]);
        }

        return $this->approvalResponse($order, $approved);
    }

    /** @return array{0: Order, 1: bool|null} */
    private function runApprovalTransaction(int $id): array
    {
        $result = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $result = DB::transaction(fn (): array => $this->approveInTransaction($id));
                break;
            } catch (QueryException $exception) {
                if ($attempt === 2) {
                    throw $exception;
                }
                usleep(10000 * ($attempt + 1));
            }
        }

        return $result;
    }

    /** @return array{0: Order, 1: bool|null} */
    private function approveInTransaction(int $id): array
    {
        // Both the status transition and invoice creation occur in this same
        // lock-protected transaction. Guarded so production never pauses inside it.
        if (config('orders.concurrency_barrier_enabled', false)) {
            ConcurrencyTestBarrier::await('approval');
        }
        $order = Order::with('items.product')->lockForUpdate()->findOrFail($id);
        PosOrderNotB2bException::assertB2b($order);

        if ($order->status === 'New') {
            $order->recordStatus('Confirmed', 'Order approved by admin');
            $this->invoiceService->createForApprovedOrder($order);

            return [$order, true];
        }

        if ($order->status === 'Confirmed') {
            // Approval retries reuse the immutable invoice and do not append
            // another status-history row.
            $this->invoiceService->createForApprovedOrder($order);

            return [$order, false];
        }

        return [$order, null];
    }

    private function approvalResponse(Order $order, ?bool $approved): JsonResponse
    {
        if ($approved === null) {
            return response()->json([
                'status' => 'error',
                'message' => "Cannot approve order with status '{$order->status}'. Only orders with status 'New' can be approved.",
            ], 422);
        }

        $order->load(['statusHistory', 'invoice']);
        if ($approved) {
            // Outbound provider failure is isolated and persisted by WhatsAppService;
            // it must never roll back this already-committed order transition.
            $this->whatsappService->notifyConfirmedOrder($order->load('outlet'));
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->formatOrderResponse($order),
        ]);
    }

    /**
     * Admin override of a B2B order's sales channel (approved CH-1). The channel is normally assigned by
     * the server at acceptance; this is the only post-order change path. A reason is mandatory and the
     * previous and new channel are audited. POS orders and cancelled orders are not overridable.
     */
    public function overrideChannel(\App\Http\Requests\OverrideOrderChannelRequest $request, int $id): JsonResponse
    {
        app(FinanceAuthorizationService::class)->assertAdminOrOwner($request->user());
        PosOrderNotB2bException::assertB2bId($id);

        $result = DB::transaction(function () use ($request, $id): array {
            $order = Order::lockForUpdate()->findOrFail($id);
            if ($order->status === 'Cancelled') {
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('The channel of a cancelled order cannot be changed.');
            }
            $previous = $order->sales_channel_id;
            $new = (int) $request->validated('sales_channel_id');
            if ($previous !== null && (int) $previous === $new) {
                return [$order, false, $previous];
            }
            $order->forceFill(['sales_channel_id' => $new])->save();

            return [$order, true, $previous];
        });

        [$order, $changed, $previous] = $result;
        if ($changed) {
            app(\App\Services\AuditLogService::class)->record('order.channel_overridden', 'order', $order->id, [
                'previous_channel_id' => $previous, 'new_channel_id' => $order->sales_channel_id, 'reason' => $request->validated('reason'),
            ], 'success', $request->user()->id);
        }

        return response()->json(['status' => 'success', 'data' => ['id' => $order->id, 'sales_channel_id' => $order->sales_channel_id, 'changed' => $changed]]);
    }

    public function cancel(CancelOrderRequest $request, int $id): JsonResponse
    {
        $reason = $request->validated('reason');
        $result = $this->invoiceService->cancelOrder($id, $request->user(), $reason);
        $invoice = $result['invoice'];
        app(\App\Services\AuditLogService::class)->record('order.cancelled', 'order', $id, [
            'invoice_status' => $invoice->status,
            'reason' => $reason,
            'restored_units' => $result['restored_units'],
        ], 'success', $request->user()->id);

        return response()->json([
            'status' => 'success',
            'data' => $this->invoiceService->format($invoice),
        ]);
    }

    /**
     * Format order for API response.
     */
    private function formatOrderResponse(Order $order, bool $includeHistory = false): array
    {
        return app(OrderFormatter::class)->format($order, $includeHistory);
    }
}
