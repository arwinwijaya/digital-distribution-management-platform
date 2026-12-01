<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VerifyPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Evidence the reviewer checked (bank reference, slip number, ...). Optional for cash.
            'verification_reference' => ['nullable', 'string', 'max:64'],
        ];
    }
}
