<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreStockMovementRequest;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\AuditLogService;
use App\Services\StockLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Persediaan: stock balances (products.stock_quantity) and the movement ledger. */
class InventoryController extends Controller
{
    public function __construct(
        private readonly StockLedgerService $ledger,
        private readonly AuditLogService $audit,
    ) {}

    public function balances(Request $request): JsonResponse
    {
        $query = Product::query()->select('id', 'name', 'sku', 'barcode', 'stock_quantity', 'is_active')->orderBy('name');
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")->orWhere('barcode', $search));
        }
        $limit = min(max((int) $request->query('limit', 25), 1), 100);
        $page = $query->paginate($limit);

        // Product hides `barcode` from default serialization (it is not part of the B2B product contract). This admin-only
        // ledger (rbac:admin_products:read) shows and searches by barcode, so expose it explicitly, as AdminProductListController does.
        $items = $page->getCollection()->each->makeVisible('barcode')->values();

        return response()->json([
            'status' => 'success',
            'data' => $items,
            'meta' => ['page' => $page->currentPage(), 'limit' => $limit, 'total' => $page->total(), 'has_more' => $page->hasMorePages()],
        ]);
    }

    public function movements(Request $request): JsonResponse
    {
        $query = StockMovement::query()->with(['product:id,name,sku', 'user:id,name'])->orderByDesc('id');
        if ($request->filled('product_id')) {
            $query->where('product_id', (int) $request->query('product_id'));
        }
        $limit = min(max((int) $request->query('limit', 25), 1), 100);
        $page = $query->paginate($limit);

        return response()->json([
            'status' => 'success',
            'data' => $page->items(),
            'meta' => ['page' => $page->currentPage(), 'limit' => $limit, 'total' => $page->total(), 'has_more' => $page->hasMorePages()],
        ]);
    }

    public function store(StoreStockMovementRequest $request): JsonResponse
    {
        $data = $request->validated();
        $movement = $this->ledger->move(
            (int) $data['product_id'], $data['type'], (int) $data['quantity'], $data['reason'], $request->user()?->id, $data['idempotency_key'],
        );
        $this->audit->record('stock.'.$data['type'], 'product', $movement->product_id, [
            'quantity_change' => $movement->quantity_change, 'balance_after' => $movement->balance_after, 'reason' => $data['reason'],
        ]);

        return response()->json(['status' => 'success', 'data' => $movement->load('product:id,name,sku')], $movement->wasRecentlyCreated ? 201 : 200);
    }
}
