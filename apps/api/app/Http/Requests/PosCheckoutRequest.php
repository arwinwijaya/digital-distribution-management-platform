<?php

namespace App\Http\Requests;

use App\Models\PaymentMethod;
use App\Services\PosCheckoutService;
use Illuminate\Contracts\Validation\Validator;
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
            'amount_received' => ['bail', 'required', 'numeric', 'gt:0', 'regex:/^[+-]?\d{0,18}\.?\d{0,18}$/', 'decimal:0,2'],
            'fulfillment' => ['required', Rule::in(PosCheckoutService::FULFILLMENT)],
            'buyer_outlet_id' => ['nullable', 'integer', 'exists:outlets,id'],
            // D3: optional walk-in identity, only meaningful when no existing outlet is the buyer. Stored as POS metadata.
            'walk_in_name' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F<>]/u', 'prohibited_unless:buyer_outlet_id,null'],
            'walk_in_phone' => ['nullable', 'string', 'min:6', 'max:40', 'regex:/^[0-9+()\-.\s]+$/', 'prohibited_unless:buyer_outlet_id,null'],
            'sales_channel_id' => ['nullable', 'integer', 'exists:sales_channels,id'],
            'idempotency_key' => ['required', 'string', 'max:64'],
            // POS-2: recipient details are required for delivery. A client fee is not accepted: the fee is server configuration.
            'delivery' => ['required_if:fulfillment,delivery', 'nullable', 'array'],
            'delivery.recipient_name' => ['required_with:delivery', 'string', 'min:2', 'max:120'],
            'delivery.phone' => ['required_with:delivery', 'string', 'min:6', 'max:40'],
            'delivery.address' => ['required_with:delivery', 'string', 'min:5', 'max:500'],
            'delivery.notes' => ['nullable', 'string', 'max:500'],
            'delivery.scheduled_for' => ['nullable', 'date', 'after:now'],
            'delivery_fee' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $method = PaymentMethod::where('code', $this->input('payment_method'))->first();
            if ($method && $method->type !== 'cash' && trim((string) $this->input('verification_reference')) === '') {
                $validator->errors()->add('verification_reference', 'Referensi verifikasi wajib untuk pembayaran non-tunai.');
            }
        });
    }
}
