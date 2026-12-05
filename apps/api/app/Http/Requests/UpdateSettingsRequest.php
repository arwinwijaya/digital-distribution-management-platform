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
            // Strict comparison: the loose `in` rule would accept numeric look-alikes such as '080' for '80' (GHSA-h2hg-mfj4-rg7q).
            'receipt_default_paper' => ['sometimes', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! in_array($value, SettingsService::PAPERS, true)) {
                    $fail('The selected receipt paper is invalid.');
                }
            }],
            'pos_delivery_fee_mode' => ['sometimes', Rule::in(SettingsService::FEE_MODES)],
            // A fixed fee needs a positive amount (free delivery is its own explicit mode); negatives are never accepted.
            'pos_delivery_fee_amount' => array_merge(
                ['bail', 'required_if:pos_delivery_fee_mode,fixed', 'nullable', 'numeric', 'min:0', 'max:99999999.99', 'regex:/^[+-]?\d{0,18}\.?\d{0,18}$/', 'decimal:0,2'],
                $this->input('pos_delivery_fee_mode') === 'fixed' ? ['gt:0'] : [],
            ),
        ];
    }
}
