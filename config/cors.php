<?php

$oauthOrigins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('COREX_OAUTH_ALLOWED_ORIGINS', '*')),
)));

return [
    'paths' => [
        'api/*',
        'oauth/token',
        'oauth/token/refresh',
        'api/v1/oauth/*',
    ],
    'allowed_methods' => ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => $oauthOrigins,
    'allowed_origins_patterns' => [],
    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'X-Requested-With',
        'X-Authorization',
        'X-POS-Terminal',
        'X-POS-Session',
        'XSource',
        'X-CSRF-TOKEN',
        'X-XSRF-TOKEN',
    ],
    'exposed_headers' => [],
    'max_age' => 600,
    'supports_credentials' => false,
];
