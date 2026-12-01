<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductPriceService
{
    /**
     * Update product price atomically with history logging.
     *
     * Price must be >= 0 (0 allowed for free items).
     */
    public function updatePrice(int $productId, float $price, User $actor): Product
    {
        return DB::transaction(function () use ($productId, $price, $actor): Product {
            $product = Product::lockForUpdate()->findOrFail($productId);
            $oldPrice = (float) $product->price;

            // No-op: same price, no history row needed
            if (abs($oldPrice - $price) < 0.005) {
                return $product;
            }

            ProductPriceHistory::create([
                'product_id' => $product->id,
                'old_price' => $oldPrice,
                'new_price' => $price,
                'changed_by' => $actor->id,
            ]);

            $product->price = $price;
            $product->save();
            app(AuditLogService::class)->record('product.price_changed', 'product', $product->id, ['old_price' => (string) $oldPrice, 'new_price' => (string) $price], 'success', $actor->id);

            return $product->fresh();
        });
    }

    /**
     * Create a product. Initial price is the starting point, so no history row.
     *
     * @param  array<string, mixed>  $data
     */
    public function createProduct(array $data): Product
    {
        $product = Product::create([
            'name' => $data['name'],
            'sku' => $data['sku'],
            'barcode' => $data['barcode'] ?? null,
            'price' => $data['price'],
            'stock_quantity' => $data['stock_quantity'] ?? 0,
            'category' => $data['category'] ?? null,
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ])->fresh();

        if ((int) $product->stock_quantity > 0) {
            app(StockLedgerService::class)->mirror($product, StockLedgerService::ADJUSTMENT, (int) $product->stock_quantity, 'product', $product->id, Auth::id(), 'Stok awal diinput admin saat produk dibuat');
        }
        app(AuditLogService::class)->record('product.created', 'product', $product->id, ['sku' => $product->sku, 'name' => $product->name, 'price' => (string) $product->price]);

        return $product;
    }

    /**
     * Update metadata only (never price). Only provided keys are written, so an
     * omitted field (e.g. is_active) is never reset by a stale form.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateDetails(int $productId, array $data): Product
    {
        return DB::transaction(function () use ($productId, $data): Product {
            $product = Product::lockForUpdate()->findOrFail($productId);
            $previousStock = (int) $product->stock_quantity;
            $product->fill(array_intersect_key($data, array_flip([
                'name', 'sku', 'barcode', 'stock_quantity', 'category', 'description', 'is_active',
            ])));
            $product->save();

            if ((int) $product->stock_quantity !== $previousStock) {
                app(StockLedgerService::class)->mirror($product, StockLedgerService::ADJUSTMENT, (int) $product->stock_quantity - $previousStock, 'product', $product->id, Auth::id(), 'Penyesuaian stok lewat edit produk');
            }
            app(AuditLogService::class)->record('product.updated', 'product', $product->id, array_intersect_key($data, array_flip(['name', 'sku', 'barcode', 'category', 'is_active', 'stock_quantity'])));

            return $product->fresh();
        });
    }

    /**
     * Deactivate rather than hard-delete: preserve order items and price history.
     */
    public function deactivate(int $productId): Product
    {
        $product = Product::findOrFail($productId);
        if ($product->is_active) {
            $product->is_active = false;
            $product->save();
        }

        return $product->fresh();
    }
}
