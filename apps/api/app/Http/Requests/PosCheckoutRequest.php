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
            // v1: cash tender only; the amount tendered is checked against the server-computed total.
            'payment_method' => ['required', Rule::in(['cash']), Rule::exists('payment_methods', 'code')->where('is_active', true)],
            'amount_received' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'fulfillment' => ['required', Rule::in(PosCheckoutService::FULFILLMENT)],
            'buyer_outlet_id' => ['nullable', 'integer', 'exists:outlets,id'],
            'sales_channel_id' => ['nullable', 'integer', 'exists:sales_channels,id'],
            'idempotency_key' => ['required', 'string', 'max:64'],
        ];
    }

    public function messages(): array
    {
        return ['payment_method.in' => 'Metode pembayaran non-tunai belum didukung di POS (butuh verifikasi, D6).'];
    }
}
