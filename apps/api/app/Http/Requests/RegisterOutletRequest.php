<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\CanonicalizesOutletPhone;
use Illuminate\Foundation\Http\FormRequest;

class RegisterOutletRequest extends FormRequest
{
    use CanonicalizesOutletPhone;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'bail|required|max:255|email|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            'phone' => 'required|string|max:32',
            'address' => 'required|string|max:255',
            'city' => 'required|string|max:255',
            'district' => 'required|string|max:255',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
        ];
    }
}
