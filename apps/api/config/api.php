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

];
