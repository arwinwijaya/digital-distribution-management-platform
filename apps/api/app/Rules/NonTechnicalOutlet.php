<?php

namespace App\Rules;

use App\Models\Outlet;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Accepts only an existing, non-technical (buyer) outlet id. The technical POS
 * seller is infrastructure and must never be selected as a buyer, credit,
 * recommendation, territory or measurement subject. Pair with `exists:outlets,id`
 * for the "does not exist" message; this rule only rejects the seller.
 */
class NonTechnicalOutlet implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Match Laravel's integer rule: malformed and overflowing IDs already fail validation.
        $outletId = filter_var($value, FILTER_VALIDATE_INT);
        if ($outletId === false) {
            return;
        }

        if (Outlet::query()->posSeller()->whereKey($outletId)->exists()) {
            $fail('The selected outlet does not exist.');
        }
    }
}
