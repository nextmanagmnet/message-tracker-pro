<?php

// Browser calls come from the site in APP_ORIGINS (comma-separated). Empty = any origin (local development only).
$origins = array_values(array_filter(array_map('trim', explode(',', (string) env('APP_ORIGINS', '')))));

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $origins ?: ['*'],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 600,
    'supports_credentials' => false,
];
