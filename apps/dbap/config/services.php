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

    // dbap <-> api 內部契約(CLAUDE §6 鐵則4 / CONTRACTS §2)。
    'internal' => [
        'token' => env('INTERNAL_TOKEN'),         // 守 /internal/*;api 端需帶相同值
        'api_url' => env('API_INTERNAL_URL'),     // dbap 拉 api 功能 manifest(§2.3)
    ],

    // 催繳(CONTRACTS §6.4):已開立(issued)帳單自 issued_at 起算的寬限天數,逾期自動停權。
    // 寬限內先轉 past_due(api 仍可用)。draft 帳單不算欠費(客戶還沒收到)。
    'billing' => [
        'dunning_grace_days' => (int) env('BILLING_DUNNING_GRACE_DAYS', 7),
    ],

    // 外部心跳(D1):排程器每 5 分鐘打一次;監控端超時沒收到就告警。空字串 = 不打。
    'heartbeat' => [
        'scheduler_url' => (string) env('SCHEDULER_HEARTBEAT_URL', ''),
    ],

    // 會員自助(D6):每個生效訂閱最多幾把「使用中、未到期」的金鑰。
    'member' => [
        'max_active_keys_per_subscription' => (int) env('MEMBER_MAX_ACTIVE_KEYS', 5),
    ],

    // 會員 email 通知總開關(#11)。關閉即靜默不寄(仍不影響業務動作)。傳輸走 MAIL_MAILER。
    'notify' => [
        'email_enabled' => (bool) env('NOTIFY_EMAIL_ENABLED', true),
    ],

    // 異常偵測門檻(#9)。anomaly:scan 每小時跑。
    'anomaly' => [
        'error_window_min' => (int) env('ANOMALY_ERROR_WINDOW_MIN', 60),   // high_error 觀察窗(分)
        'error_min_sample' => (int) env('ANOMALY_ERROR_MIN_SAMPLE', 20),   // 樣本量門檻
        'error_warn' => (float) env('ANOMALY_ERROR_WARN', 0.3),            // 失敗率 warning
        'error_crit' => (float) env('ANOMALY_ERROR_CRIT', 0.6),            // 失敗率 critical
        'spike_factor' => (float) env('ANOMALY_SPIKE_FACTOR', 3.0),        // 近 24h > factor × 每日均值
        'spike_baseline_days' => (int) env('ANOMALY_SPIKE_BASELINE_DAYS', 7),
        'spike_min_units' => (int) env('ANOMALY_SPIKE_MIN_UNITS', 1000),   // 低於此量不判 spike
        'multi_ip_window_min' => (int) env('ANOMALY_MULTI_IP_WINDOW_MIN', 60),  // multi_ip 觀察窗(分)
        'multi_ip_warn' => (int) env('ANOMALY_MULTI_IP_WARN', 5),          // 不重複 IP 數 warning
        'multi_ip_crit' => (int) env('ANOMALY_MULTI_IP_CRIT', 10),         // 不重複 IP 數 critical
        'cooldown_hours' => (int) env('ANOMALY_COOLDOWN_HOURS', 24),       // 同金鑰同類型去重窗
    ],

];
