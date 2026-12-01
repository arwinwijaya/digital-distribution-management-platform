<?php

namespace App\Http\Requests;

use App\Services\SettingsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'company_name' => ['sometimes', 'required', 'string', 'max:120'],
            'company_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'company_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:160'],
            'receipt_default_paper' => ['sometimes', Rule::in(SettingsService::PAPERS)],
            'pos_delivery_fee_mode' => ['sometimes', Rule::in(SettingsService::FEE_MODES)],
            // A fixed fee needs a positive amount (free delivery is its own explicit mode); negatives are never accepted.
            'pos_delivery_fee_amount' => array_merge(
                ['required_if:pos_delivery_fee_mode,fixed', 'nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
                $this->input('pos_delivery_fee_mode') === 'fixed' ? ['gt:0'] : [],
            ),
        ];
    }
}
