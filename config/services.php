<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'myfatoorah' => [
        'api_key' => env('MYFATOORAH_API_KEY'),
        'base_url' => env('MYFATOORAH_BASE_URL'),
    ],

    // Fawaterk payment gateway. API v3 is used once the OAuth client id/secret are set
    // (dashboard: Integrations → OAuth client credentials); until then the old v2 API (ends 31 Dec 2026).
    'fawaterk' => [
        'base_url' => env('FAWATERK_BASE_URL', 'https://app.fawaterk.com'), // staging: https://staging.fawaterk.com
        'api_key' => env('FAWATERK_API_KEY'),             // vendor API key: v2 calls + webhook signatures
        'client_id' => env('FAWATERK_CLIENT_ID'),
        'client_secret' => env('FAWATERK_CLIENT_SECRET'),
        'verify_webhooks' => (bool) env('FAWATERK_VERIFY_WEBHOOKS', true), // reject webhooks with a wrong signature
    ],

];
