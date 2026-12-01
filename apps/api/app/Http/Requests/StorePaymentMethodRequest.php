<?php

namespace App\Http\Requests;

use App\Models\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePaymentMethodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtolower(trim($this->input('code')))]);
        }
    }

    public function rules(): array
    {
        $id = $this->route('id');

        return [
            // The code is the stable identifier stored on payments; it cannot be renamed.
            'code' => $id ? ['prohibited'] : ['required', 'string', 'max:32', 'regex:/^[a-z0-9][a-z0-9_]*$/', 'unique:payment_methods,code'],
            'name' => [$id ? 'sometimes' : 'required', 'string', 'max:80'],
            'type' => [$id ? 'sometimes' : 'required', Rule::in(PaymentMethod::TYPES)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
