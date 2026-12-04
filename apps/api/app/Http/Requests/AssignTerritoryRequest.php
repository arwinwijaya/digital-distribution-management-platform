<?php

namespace App\Http\Requests;

use App\Rules\NonTechnicalOutlet;
use Illuminate\Foundation\Http\FormRequest;

class AssignTerritoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && app(\App\Services\FinanceAuthorizationService::class)->canManage($this->user(), 'analytics');
    }

    public function rules(): array
    {
        return [
            'outlet_id' => ['required', 'integer', 'exists:outlets,id', new NonTechnicalOutlet],
        ];
    }
}
