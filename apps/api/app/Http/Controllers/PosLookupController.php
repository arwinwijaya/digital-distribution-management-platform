<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\PosLookupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PosLookupController extends Controller
{
    public function __construct(private readonly PosLookupService $lookup) {}

    /** Resolve a scanned/typed code to a purchasable product (read-only). */
    public function lookup(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['nullable', 'string', 'max:255']]);

        $result = $this->lookup->lookup($validated['code'] ?? null);

        if ($result['status'] === 'unavailable') {
            return response()->json(['status' => 'error', 'message' => PosLookupService::NOT_AVAILABLE], 422);
        }

        if ($result['status'] === 'not_found') {
            return response()->json(['status' => 'error', 'message' => 'Produk tidak ditemukan'], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'match' => $result['match'],
                'product' => $result['product'] ? $this->format($result['product']) : null,
                'choices' => array_map(fn (Product $p) => $this->format($p), $result['choices']),
                'total' => $result['total'],
                'truncated' => $result['truncated'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function format(Product $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'price' => $product->price,
            'stock_quantity' => $product->stock_quantity,
            'category' => $product->category,
        ];
    }
}
