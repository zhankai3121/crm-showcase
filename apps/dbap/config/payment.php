<?php

// 金流與假金流沙盒設定(CONTRACTS §1 payment_transactions / payment_webhook_events)。
// 假金流預設關閉(PAYMENT_MOCK_ENABLED=false),避免正式環境誤開;
// 開發 / 測試開啟後走同一套 Driver + HMAC 驗簽 + Webhook 冪等管線,日後切換綠界 / 藍新只換 Driver。
return [
    'default' => env('PAYMENT_DEFAULT_GATEWAY', 'mock'),

    'mock' => [
        // 總開關:未開時所有假收銀台 / 模擬器 / mock webhook 一律回 404。
        'enabled' => (bool) env('PAYMENT_MOCK_ENABLED', false),

        // 簽章密鑰(仿綠界 CheckMacValue 的 HMAC-SHA256)。未填時由 APP_KEY 衍生,仍跑完整驗簽。
        'secret' => (string) env('PAYMENT_MOCK_SECRET', ''),

        // 付款成功時自動開立假電子發票號碼(格式 MK + 8 碼數字)。
        'einvoice_auto_issue' => (bool) env('PAYMENT_MOCK_EINVOICE_AUTO_ISSUE', true),
    ],
];
