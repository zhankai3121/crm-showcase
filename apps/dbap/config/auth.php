<?php

use App\Models\Agent;
use App\Models\Member;

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | 強制兩步驟驗證的角色(D5)
    |--------------------------------------------------------------------------
    |
    | 這些角色未啟用 2FA 前,後台只放行帳號設定(EnforceTwoFactorEnrollment)。
    | AUTH_REQUIRE_2FA_ROLES 逗號分隔,預設 owner;空字串 = 不強制。
    |
    */

    'require_2fa_roles' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('AUTH_REQUIRE_2FA_ROLES', 'owner')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | 鎖定變更帳密與 2FA 的公開展示帳號(程-5)
    |--------------------------------------------------------------------------
    |
    | 清單內的管理員與會員帳號禁止修改密碼、首次設定與變更 2FA,避免訪客鎖死展示帳號。
    | AUTH_LOCKED_DEMO_EMAILS 逗號分隔;留空則不鎖定任何帳號。
    |
    */

    'locked_demo_emails' => array_values(array_filter(array_map(
        fn (string $v): string => mb_strtolower(trim($v)),
        explode(',', (string) env('AUTH_LOCKED_DEMO_EMAILS', 'viewer@showcase.test,demo@showcase.test,overdue@showcase.test')),
    ))),

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        // 管理後台(front):session cookie,provider 是 agents。
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        // 會員自助前端(front-member):同樣走 session cookie,但認的是 members 表。
        // 兩個前端在正式環境是不同網域 → cookie 天然隔離。
        'member' => [
            'driver' => 'session',
            'provider' => 'members',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', Agent::class),
        ],

        'members' => [
            'driver' => 'eloquent',
            'model' => Member::class,
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
