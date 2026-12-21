<?php

// 會員「使用 Google 登入」:經自架 OAuth broker(OIDC provider,只接 Google)。
// broker 原始碼不在本 repo;本站只把它當標準 OIDC provider 用(authorization code + PKCE S256)。
// 四個值任一沒填 = 功能關閉(登入頁不顯示按鈕、路由回 404)。
return [
    // 瀏覽器看得到的 broker 網址(授權頁轉址用)= broker 的 APP_URL / issuer。https,只有 localhost 可 http。
    'base_url' => env('BROKER_BASE_URL'),

    // dbap 伺服器端換 token / 讀 userinfo 用的網址。容器內 localhost 不是 host,
    // 開發時填 http://host.docker.internal:8100;沒填 = 同 base_url。
    'internal_url' => env('BROKER_INTERNAL_URL'),

    // broker 端 `php artisan broker:register-site` 發的。secret 只放 .env。
    'client_id' => env('BROKER_CLIENT_ID'),
    'client_secret' => env('BROKER_CLIENT_SECRET'),

    // 必須與 broker 註冊的完全一致。是 front-member 的網址(callback 經前端反代進 dbap),不是 dbap 的。
    'redirect' => env('BROKER_REDIRECT_URI'),
];
