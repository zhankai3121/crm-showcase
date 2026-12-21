<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'admin/*', 'member/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // front(:5173/15173)呼叫 /admin/*、front-member(:5174/15174)呼叫 /member/*。
    // token 認證,不需 credentials。host 埠因衝突由 override 映到 1xxxx(瀏覽器實際 origin)。
    'allowed_origins' => array_values(array_filter([
        env('FRONTEND_URL'),
        env('FRONTEND_MEMBER_URL'),
        'http://localhost:5173',
        'http://localhost:15173',
        'http://localhost:5174',
        'http://localhost:15174',
    ])),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
