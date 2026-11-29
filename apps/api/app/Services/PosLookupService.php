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
 * returned as addable. Name search filters by purchasability in SQL before
 * the choice cap and reports `total`/`truncated` so a capped list is never
 * mistaken for the complete set.
 */
class PosLookupService
{
    public const NOT_AVAILABLE = 'Produk tidak tersedia';

    public const NOT_FOUND = 'Produk tidak ditemukan';

    public const CHOICE_LIMIT = 20;

    /**
     * @return array{status: string, match: ?string, product: ?Product, choices: array<int, Product>, total: int, truncated: bool}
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
        $matching = fn (): Builder => $this->products()
            ->whereRaw("LOWER(products.name) LIKE LOWER(?) ESCAPE '\'", ['%'.$escaped.'%']);

        // Purchasability is applied in SQL (same semantics as isPurchasable())
        // BEFORE the choice cap, so unpurchasable rows can never crowd out
        // purchasable ones.
        $total = $matching()->purchasable()->count();
        if ($total === 0) {
            // "unavailable" only when something matches but none is purchasable.
            return $this->result($matching()->exists() ? 'unavailable' : 'not_found');
        }

        $purchasable = $matching()->purchasable()
            ->orderBy('products.id')
            ->limit(self::CHOICE_LIMIT)
            ->get();

        // A single purchasable name match is unambiguous; several are choices.
        // When more than CHOICE_LIMIT match, `truncated` makes the partial set explicit.
        return $total === 1
            ? $this->result('found', 'name', $purchasable->first(), [], 1)
            : $this->result('choices', 'name', null, $purchasable->all(), $total);
    }

    private function single(string $match, Product $product): array
    {
        return $product->isPurchasable()
            ? $this->result('found', $match, $product, [], 1)
            : $this->result('unavailable');
    }

    private function products(): Builder
    {
        return Product::query()->with('supplier');
    }

    /**
     * @param  array<int, Product>  $choices
     * @return array{status: string, match: ?string, product: ?Product, choices: array<int, Product>, total: int, truncated: bool}
     */
    private function result(string $status, ?string $match = null, ?Product $product = null, array $choices = [], int $total = 0): array
    {
        return [
            'status' => $status,
            'match' => $match,
            'product' => $product,
            'choices' => $choices,
            'total' => $total,
            'truncated' => $total > count($choices) + ($product !== null ? 1 : 0),
        ];
    }
}
