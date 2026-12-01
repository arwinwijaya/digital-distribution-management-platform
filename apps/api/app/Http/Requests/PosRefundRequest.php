<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PosRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['reason', 'reference'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            // How the money was returned (text from the actor). Required for cash too; never auto-generated.
            'reference' => ['required', 'string', 'min:1', 'max:64'],
            'idempotency_key' => ['required', 'string', 'max:64'],
            // Only goods physically returned AND saleable are restocked; omitted or 0 means no stock change.
            'items' => ['nullable', 'array', 'max:200'],
            'items.*.order_item_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity_restocked' => ['required', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
