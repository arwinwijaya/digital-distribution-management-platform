<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OverrideOrderChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sales_channel_id' => ['required', 'integer', Rule::exists('sales_channels', 'id')->where('is_active', true)],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ];
    }
}
