<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'type' => ['required', Rule::in(['stock_in', 'stock_out', 'adjustment'])],
            'quantity' => ['required', 'integer', 'not_in:0', 'between:-1000000,1000000'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'idempotency_key' => ['required', 'string', 'max:64'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        // stock_in / stock_out are directional: the sign comes from the type.
        $validator->after(function (Validator $validator): void {
            if (in_array($this->input('type'), ['stock_in', 'stock_out'], true) && (int) $this->input('quantity') < 0) {
                $validator->errors()->add('quantity', 'Jumlah harus positif untuk stok masuk/keluar.');
            }
        });
    }
}
