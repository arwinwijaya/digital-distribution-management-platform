<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Goods that came back after a failed POS delivery: what returned and how much of it is saleable. */
class PosDeliveryReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.order_item_id' => ['required', 'integer'],
            'items.*.quantity_returned' => ['required', 'integer', 'min:0', 'max:100000'],
            'items.*.quantity_saleable' => ['required', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
