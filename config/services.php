<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    'paystack' => [
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
        'callback_url' => env('PAYSTACK_CALLBACK_URL', 'https://api.almaxcloud.com'),
    ],

    'xconnect' => [
        'stun_server' => env('XCONNECT_STUN_SERVER', 'stun:stun.l.google.com:19302'),
        'turn_urls' => array_values(array_filter(array_map(
            static fn (string $url): string => trim($url),
            explode(',', (string) env('XCONNECT_TURN_URLS', '')),
        ))),
        'turn_shared_secret' => env('XCONNECT_TURN_SHARED_SECRET'),
    ],

    'corex_browser' => [
        'ticket_secret' => env('COREX_BROWSER_TICKET_SECRET'),
        'url' => env('COREX_BROWSER_URL'),
    ],

    'google_drive' => [
        'client_id' => env('GOOGLE_DRIVE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_DRIVE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_DRIVE_REDIRECT_URI'),
        'frontend_url' => env('COREX_FRONTEND_URL'),
    ],

    'corex_kyc_return_origins' => array_values(array_filter(array_map(
        static fn (string $origin): string => rtrim(trim($origin), '/'),
        explode(',', (string) env(
            'COREX_KYC_RETURN_ORIGINS',
            'https://app.almaxcloud.com,https://testnet.almaxcloud.net,http://127.0.0.1,http://127.0.0.1:8000,http://localhost,http://localhost:8000,http://[::1],http://[::1]:8000',
        )),
    ))),

];
