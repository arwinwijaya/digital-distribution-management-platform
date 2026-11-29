<?php

return [
    // Server-side kill switch. POS writes remain unavailable unless an
    // operator explicitly enables them after all release gates are met.
    'writes_enabled' => env('POS_WRITES_ENABLED', false) === true,
];
