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

    // dbap ↔ api 內部契約(CONTRACTS §2)。token 兩邊一致;dbap_url 容器間用服務名稱。
    'internal' => [
        'dbap_url' => env('DBAP_INTERNAL_URL', 'http://dbap:8000'),
        'token' => env('INTERNAL_TOKEN'),
    ],

    // 對外 API 限流(見 App\Providers\RateLimitServiceProvider)。
    'v1' => [
        'ip_rate_per_min' => (int) env('V1_IP_RATE_PER_MIN', 600),    // 每 IP:只擋垃圾,B2B 共用 NAT 要給寬
        'key_rate_per_min' => (int) env('V1_KEY_RATE_PER_MIN', 600),  // 每把金鑰:所有功能合計
    ],

];
