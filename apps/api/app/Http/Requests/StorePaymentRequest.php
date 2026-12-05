<?php

namespace App\Http\Requests;

use App\Exceptions\PosOrderNotB2bException;
use App\Models\Order;
use App\Services\FinanceAuthorizationService;
use Illuminate\Foundation\Http\FormRequest;

class StorePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && (
            app(FinanceAuthorizationService::class)->isAdmin($user)
            || app(FinanceAuthorizationService::class)->isFinance($user)
            || app(FinanceAuthorizationService::class)->hasCurrentRole($user, 'outlet')
        );
    }

    protected function prepareForValidation(): void
    {
        // Accept the public server-generated order reference as well as the
        // internal numeric key returned by the order API.
        $reference = $this->input('order_id');
        if (is_string($reference) && !ctype_digit($reference)) {
            $order = Order::where('order_id', $reference)->first();
            if ($order) {
                $this->merge(['order_id' => $order->id]);
            }
        }
    }

    protected function passedValidation(): void
    {
        // Reject before the service takes locks and before the status gate.
        PosOrderNotB2bException::assertB2bId($this->input('order_id'));
    }

    public function rules(): array
    {
        return [
            'order_id' => ['required', 'integer', 'exists:orders,id'],
            'amount' => ['bail', 'required', 'numeric', 'gt:0', 'regex:/^[+-]?\d{0,18}\.?\d{0,18}$/', 'decimal:0,2'],
            'payment_method' => ['required', 'string', 'in:cash,bank_transfer,bank,transfer,other',
                // Admins can deactivate a method in Pengaturan; deactivated methods are refused here.
                \Illuminate\Validation\Rule::exists('payment_methods', 'code')->where('is_active', true)],
            'idempotency_key' => ['required', 'string', 'max:64'],
        ];
    }
}
