<?php

namespace App\Http\Requests;

use App\Services\PosCheckoutService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PosCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            // The amount tendered/verified is always checked against the server-computed total.
            'payment_method' => ['required', 'string', Rule::exists('payment_methods', 'code')->where('is_active', true)],
            // D6: required for non-cash methods (checked in withValidator); the actor attests it was verified.
            'verification_reference' => ['nullable', 'string', 'max:64'],
            'amount_received' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'fulfillment' => ['required', Rule::in(PosCheckoutService::FULFILLMENT)],
            'buyer_outlet_id' => ['nullable', 'integer', 'exists:outlets,id'],
            'sales_channel_id' => ['nullable', 'integer', 'exists:sales_channels,id'],
            'idempotency_key' => ['required', 'string', 'max:64'],
        ];
    }

    public function withValidator(\Illuminate\Contracts\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Contracts\Validation\Validator $validator): void {
            $method = \App\Models\PaymentMethod::where('code', $this->input('payment_method'))->first();
            if ($method && $method->type !== 'cash' && trim((string) $this->input('verification_reference')) === '') {
                $validator->errors()->add('verification_reference', 'Referensi verifikasi wajib untuk pembayaran non-tunai.');
            }
        });
    }
}
