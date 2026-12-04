<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Per-client request limit (requests per minute)
    |--------------------------------------------------------------------------
    |
    | Applied by the `api` rate limiter in RouteServiceProvider, keyed by user id (or IP when unauthenticated). The
    | production default is 60 and must not be changed without the owner's approval. The variable exists so the throw-away
    | browser E2E stack (scripts/e2e-isolated.sh), where one fictional account drives many specs inside a single minute,
    | can run without measuring the limiter instead of the product. Values below 1 fall back to the default.
    |
    */
    'rate_limit_per_minute' => max(1, (int) env('API_RATE_LIMIT_PER_MINUTE', 60)),

    /*
    |--------------------------------------------------------------------------
    | Risk-based per-category budgets (requests per minute, per user or IP)
    |--------------------------------------------------------------------------
    |
    | Opt-in extra limiters (`throttle:api-<category>`) for sensitive or expensive endpoints. They are ADDITIONAL to the
    | general limiter above and independent of each other. `null` (the default) means no extra limit, so production behaviour
    | is unchanged until the owner approves values; a missing, non-numeric or < 1 value also yields `null` (never a limit of
    | 0). Proposed baselines awaiting approval (BD-05): lookup 180, report 30, pos_checkout 30, payment_verify 20,
    | payment_reverse 10 (covers payment reversal and POS refund).
    |
    */
    'category_rate_limits' => (function (): array {
        $limits = [];
        foreach (['lookup', 'report', 'pos_checkout', 'payment_verify', 'payment_reverse'] as $category) {
            $raw = env('API_RATE_LIMIT_'.strtoupper($category).'_PER_MINUTE');
            $limits[$category] = (is_numeric($raw) && (int) $raw >= 1) ? (int) $raw : null;
        }

        return $limits;
    })(),

];
