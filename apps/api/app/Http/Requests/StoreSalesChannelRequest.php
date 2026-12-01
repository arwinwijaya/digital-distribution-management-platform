<?php

namespace App\Http\Requests;

use App\Models\SalesChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSalesChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
    }

    public function rules(): array
    {
        $channel = $this->route('id');

        return [
            'code' => [$channel ? 'sometimes' : 'required', 'string', 'max:32', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/', Rule::unique('sales_channels', 'code')->ignore($channel)],
            'name' => [$channel ? 'sometimes' : 'required', 'string', 'max:120'],
            'type' => [$channel ? 'sometimes' : 'required', Rule::in(SalesChannel::TYPES)],
            'description' => ['nullable', 'string', 'max:1000'],
            'address' => ['nullable', 'string', 'max:255'],
            'contact' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
