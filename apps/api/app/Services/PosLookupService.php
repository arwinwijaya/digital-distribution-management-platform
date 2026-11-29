<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * Single POS lookup path (scanner, manual, camera, simulation).
 *
 * Order: exact barcode -> exact SKU -> name search. Barcode and SKU equality
 * is case-sensitive on both supported engines (SQLite BINARY / PostgreSQL
 * deterministic collation). Edge whitespace is stripped; empty input never
 * triggers a lookup. Products that fail Product::isPurchasable() are never
 * returned as addable.
 */
class PosLookupService
{
    public const NOT_AVAILABLE = 'Produk tidak tersedia';

    public const NOT_FOUND = 'Produk tidak ditemukan';

    public const CHOICE_LIMIT = 20;

    /**
     * @return array{status: string, match: ?string, product: ?Product, choices: array<int, Product>}
     */
    public function lookup(?string $rawCode): array
    {
        $code = Product::normalizeCode($rawCode);
        if ($code === null) {
            return $this->result('empty');
        }

        foreach (['barcode', 'sku'] as $column) {
            $product = $this->products()->where($column, $code)->first();
            if ($product !== null) {
                // An exact code hit is final: never fall through to another product.
                return $this->single($column, $product);
            }
        }

        return $this->byName($code);
    }

    private function byName(string $code): array
    {
        $escaped = addcslashes($code, '\%_');
        $matches = $this->products()
            ->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '\'", ['%'.$escaped.'%'])
            ->orderBy('id')
            ->limit(self::CHOICE_LIMIT)
            ->get();

        if ($matches->isEmpty()) {
            return $this->result('not_found');
        }

        $purchasable = $matches->filter(fn (Product $product) => $product->isPurchasable())->values();
        if ($purchasable->isEmpty()) {
            return $this->result('unavailable');
        }

        // A single purchasable name match is unambiguous; several are choices.
        return $purchasable->count() === 1
            ? $this->result('found', 'name', $purchasable->first())
            : $this->result('choices', 'name', null, $purchasable->all());
    }

    private function single(string $match, Product $product): array
    {
        return $product->isPurchasable()
            ? $this->result('found', $match, $product)
            : $this->result('unavailable');
    }

    private function products(): Builder
    {
        return Product::query()->with('supplier');
    }

    /**
     * @param  array<int, Product>  $choices
     * @return array{status: string, match: ?string, product: ?Product, choices: array<int, Product>}
     */
    private function result(string $status, ?string $match = null, ?Product $product = null, array $choices = []): array
    {
        return ['status' => $status, 'match' => $match, 'product' => $product, 'choices' => $choices];
    }
}
