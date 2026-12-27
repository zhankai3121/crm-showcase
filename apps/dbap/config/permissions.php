<?php

// 操作權限目錄(單一事實來源)。新增功能 → 這裡加一行 → `php artisan permissions:sync`
// 就自動建好權限並全給 owner。權限名 = "{module}.{ability}"(guard=web)。
//
// 注意:系統設定 / 品牌 / 子管理員管理「不」放這裡 —— 那些是 owner 專屬、不可委派(見 routes 用 role:owner)。
return [

    // 模組 => 標籤 + 能力。view=檢視(讀)、manage=管理(寫)。
    'modules' => [
        'members' => ['label' => '客戶', 'abilities' => ['view', 'manage']],
        'relations' => ['label' => '關聯總覽', 'abilities' => ['view']],
        'plans' => ['label' => '方案', 'abilities' => ['view', 'manage']],
        'subscriptions' => ['label' => '訂閱', 'abilities' => ['view', 'manage']],
        'apikeys' => ['label' => 'API Key', 'abilities' => ['view', 'manage']],
        'features' => ['label' => '功能', 'abilities' => ['view', 'manage']],
        'invoices' => ['label' => '帳單', 'abilities' => ['view', 'manage']],
        'audit' => ['label' => '稽核', 'abilities' => ['view']],
    ],

    'ability_labels' => [
        'view' => '檢視',
        'manage' => '管理',
    ],

    // 範本:一鍵套一組權限(指派時展開,不另存成 role)。
    'templates' => [
        'support' => [
            'label' => '客服',
            'permissions' => ['members.view', 'members.manage', 'subscriptions.view', 'apikeys.view', 'audit.view'],
        ],
        'billing' => [
            'label' => '計費',
            'permissions' => [
                'relations.view', 'plans.view', 'plans.manage', 'subscriptions.view', 'subscriptions.manage',
                'invoices.view', 'invoices.manage', 'features.view', 'audit.view',
            ],
        ],
        'readonly' => [
            'label' => '唯讀',
            'permissions' => ['members.view', 'relations.view', 'plans.view', 'subscriptions.view', 'apikeys.view', 'features.view', 'invoices.view', 'audit.view'],
        ],
    ],
];
