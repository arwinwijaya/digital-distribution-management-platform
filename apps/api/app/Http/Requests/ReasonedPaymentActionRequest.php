<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Reject and reverse both require a human-readable reason; reverse also accepts an idempotency key. */
class ReasonedPaymentActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim($this->input('reason'))]);
        }
    }
}
