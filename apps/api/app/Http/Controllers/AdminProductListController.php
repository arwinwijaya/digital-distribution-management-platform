<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\FinanceAuthorizationService;
use App\Support\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin product list: the same filters, sorting, pagination and meta as the
 * catalog (`GET /products`, whose contract is unchanged), plus the POS barcode
 * which the model hides from every general payload.
 *
 * Extra behaviour: `search` matches name or SKU (substring) or a barcode
 * (exact); `barcode` is an exact match; `barcode_status=with|without`.
 * Admin-only via the route's `rbac:admin_products:read`, re-asserted here as
 * defence in depth.
 */
class AdminProductListController extends ProductController
{
    public function index(Request $request): JsonResponse
    {
        app(FinanceAuthorizationService::class)->assertAdminOrOwner($request->user());

        return parent::index($request);
    }

    protected function serializeProduct(Product $product): array
    {
        $product->makeVisible('barcode');

        return parent::serializeProduct($product);
    }

    protected function applySearch(Builder $query, Request $request): Builder
    {
        $term = Product::normalizeCode(ListQuery::scalarString($request, 'search', '')) ?? '';
        if ($term !== '') {
            // Case-insensitive on every database: LIKE is case-sensitive on PostgreSQL (production), not on SQLite.
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($term)).'%';
            $query->where(fn (Builder $group) => $group
                ->whereRaw('LOWER(products.name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(products.sku) LIKE ?', [$like])
                ->orWhere('products.barcode', $term));
        }

        $barcode = Product::normalizeCode(ListQuery::scalarString($request, 'barcode', '')) ?? '';
        if ($barcode !== '') {
            $query->where('products.barcode', $barcode);
        }

        $status = ListQuery::scalarString($request, 'barcode_status', '');
        if ($status === 'with') {
            $query->whereNotNull('products.barcode')->where('products.barcode', '!=', '');
        } elseif ($status === 'without') {
            $query->where(fn (Builder $missing) => $missing->whereNull('products.barcode')->orWhere('products.barcode', ''));
        }

        return $query;
    }
}
