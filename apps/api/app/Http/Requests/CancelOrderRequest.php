<?php

namespace App\Http\Requests;

use App\Services\FinanceAuthorizationService;
use Illuminate\Foundation\Http\FormRequest;

class CancelOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && app(FinanceAuthorizationService::class)->canManage($user, 'orders');
    }

    public function rules(): array
    {
        return ['reason' => ['sometimes', 'nullable', 'string', 'max:255']];
    }
}
