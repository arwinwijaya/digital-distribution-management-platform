<?php

namespace App\Http\Requests;

use App\Models\Product;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Metadata-only product edit. Price is deliberately NOT accepted here: price
 * changes go through PATCH /admin/products/{id} so they are always recorded in
 * price history and a stale edit form can never overwrite a newer price.
 * Fields are `sometimes`, so a partial payload never resets omitted fields.
 */
class UpdateProductDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Barcodes are opaque strings: strip edge whitespace, empty becomes null. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('barcode'))) {
            $this->merge(['barcode' => Product::normalizeCode($this->input('barcode'))]);
        }
    }

    /**
     * @return array<string, array<int, ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'sku' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('products', 'sku')->ignore((int) $this->route('id'))],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:64', Rule::unique('products', 'barcode')->ignore((int) $this->route('id'))],
            'stock_quantity' => ['sometimes', 'required', 'integer', 'min:0', 'max:2147483647'],
            'category' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }
}
