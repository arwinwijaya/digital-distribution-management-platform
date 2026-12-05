<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDeliveryStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && (in_array($user->role, ['admin', 'sales', 'driver'], true) || app(\App\Services\FinanceAuthorizationService::class)->canManage($user, 'delivery'));
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:assigned,in_progress,delivered,failed'],
            'recipient_name' => ['required_if:status,delivered', 'nullable', 'string', 'max:255'],
            'proof_of_delivery_url' => ['required_if:status,delivered', 'nullable', 'url', 'max:2048'],
            'proof_of_delivery' => ['sometimes', 'nullable', 'array'],
            // No `sometimes` on nested keys: GHSA-f3ph-5p6j-34xr skips nested `sometimes` rules for the `__missing__` sentinel.
            'proof_of_delivery.photo_url' => ['nullable', 'url', 'max:2048'],
            'proof_of_delivery.signature_url' => ['nullable', 'url', 'max:2048'],
            'failure_reason' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
