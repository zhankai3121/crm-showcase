<?php

use App\Http\Controllers\Admin\AgentController;
use App\Http\Controllers\Admin\AnomalyController;
use App\Http\Controllers\Admin\ApiKeyController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\FeatureController;
use App\Http\Controllers\Admin\InvoiceController;
use App\Http\Controllers\Admin\MemberController;
use App\Http\Controllers\Admin\MockPaymentController;
use App\Http\Controllers\Admin\NotificationLogController;
use App\Http\Controllers\Admin\PlanController;
use App\Http\Controllers\Admin\QuotaController;
use App\Http\Controllers\Admin\SubscriptionController;
use App\Http\Controllers\Admin\SystemController;
use App\Http\Controllers\Admin\TwoFactorController;
use App\Http\Controllers\Admin\WhitelistController;
use Illuminate\Support\Facades\Route;

/*
 * 管理後台 API(REQUIREMENTS §5,MVP 六塊 + audit)。prefix `admin`(見 bootstrap/app.php)。
 * 認證:session cookie(guard web,HttpOnly)+ CSRF。RBAC:owner 全權;support 管客戶;
 * billing 管金流/方案/訂閱/金鑰。
 */

// CSRF cookie:前端在登入(或任何寫入)之前先打這支拿 XSRF-TOKEN。
// 走 GET → CSRF 中介層只發 cookie 不驗證,回 204。
Route::get('csrf-cookie', fn () => response()->noContent());

// 登入節流(C4.2):5 次 / 15 分,IP 與帳號各一個桶,任一滿就擋。
Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');

// 第二步驟(TOTP)。同樣掛 login 桶:6 位數只有一百萬種組合,沒節流的暴力破解是分鐘級的事。
Route::post('login/2fa', [AuthController::class, 'loginTwoFactor'])->middleware('throttle:login');

// 品牌外觀(站名 + logo)公開可讀:登入頁 / 瀏覽器標題 / favicon 在認證前就要用。
Route::get('branding', [SystemController::class, 'branding']);

// must_change:未完成首次帳密設定前,僅放行 me/logout/account/*(M2,伺服器端強制)。
// require_2fa:AUTH_REQUIRE_2FA_ROLES 內的角色未啟用 2FA 前,同樣只放行帳號設定(D5)。
Route::middleware(['auth:web', 'active', 'must_change', 'require_2fa'])->group(function (): void {
    Route::get('me', [AuthController::class, 'me']);
    Route::post('logout', [AuthController::class, 'logout']);
    Route::put('account/setup', [AuthController::class, 'setupCredentials']);
    Route::put('account/password', [AuthController::class, 'changePassword']);

    // 自己的兩步驟驗證(每支都只動 $request->user(),不接受任何 agent id)。
    Route::get('account/2fa', [TwoFactorController::class, 'status']);
    Route::post('account/2fa', [TwoFactorController::class, 'start']);
    Route::put('account/2fa', [TwoFactorController::class, 'confirm']);
    Route::delete('account/2fa', [TwoFactorController::class, 'disable']);

    // 儀表板:任何登入管理員(著陸頁,不細分權限)。
    Route::get('dashboard', [DashboardController::class, 'index']);
    // 前端錯誤回報:任何登入管理員的瀏覽器都要能回報。
    Route::post('system/client-errors', [SystemController::class, 'reportClientError']);

    // ---- 把關改為「操作權限」(permission:<module>.<view|manage>);owner 由 Gate::before 全通 ----

    // 客戶
    Route::middleware('permission:members.view')->group(function (): void {
        Route::get('members', [MemberController::class, 'index']);
        Route::get('members/{member}', [MemberController::class, 'show']);
    });
    Route::middleware('permission:members.manage')->group(function (): void {
        Route::post('members', [MemberController::class, 'store']);
        Route::put('members/{member}', [MemberController::class, 'update']);
        Route::patch('members/{member}/status', [MemberController::class, 'updateStatus']);
        // 重設密碼會寄信:另外掛寄信類限流(3 / 小時 / 目標帳號)。
        Route::post('members/{member}/reset-password', [MemberController::class, 'resetPassword'])
            ->middleware('throttle:password-reset');
    });

    // 方案 + 配額
    Route::middleware('permission:plans.view')->group(function (): void {
        Route::get('plans', [PlanController::class, 'index']);
        Route::get('plans/{plan}', [PlanController::class, 'show']);
    });
    Route::middleware('permission:plans.manage')->group(function (): void {
        Route::post('plans', [PlanController::class, 'store']);
        Route::put('plans/{plan}', [PlanController::class, 'update']);
        Route::delete('plans/{plan}', [PlanController::class, 'destroy']);
        Route::put('plans/{plan}/quotas', [QuotaController::class, 'upsert']);
        Route::delete('plans/{plan}/quotas/{feature}', [QuotaController::class, 'destroy']);
    });

    // 功能
    Route::middleware('permission:features.view')->group(function (): void {
        Route::get('features', [FeatureController::class, 'index']);
    });
    Route::middleware('permission:features.manage')->group(function (): void {
        Route::post('features', [FeatureController::class, 'store']);
        Route::patch('features/{feature}', [FeatureController::class, 'update']);
        Route::post('features/sync', [FeatureController::class, 'sync']);
    });

    // 訂閱(close-period 屬訂閱層級寫入)
    Route::middleware('permission:subscriptions.view')->group(function (): void {
        Route::get('subscriptions', [SubscriptionController::class, 'index']);
        Route::get('subscriptions/{subscription}', [SubscriptionController::class, 'show']);
        Route::get('mock-payment/status', [MockPaymentController::class, 'status']);
    });
    Route::middleware('permission:subscriptions.manage')->group(function (): void {
        Route::post('subscriptions', [SubscriptionController::class, 'store']);
        Route::put('subscriptions/{subscription}', [SubscriptionController::class, 'update']);
        Route::post('subscriptions/{subscription}/suspend', [SubscriptionController::class, 'suspend']);
        Route::post('subscriptions/{subscription}/resume', [SubscriptionController::class, 'resume']);
        Route::post('subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel']);
        Route::post('subscriptions/{subscription}/close-period', [SubscriptionController::class, 'closePeriod']);
        Route::post('subscriptions/{subscription}/mock-payment/simulate', [MockPaymentController::class, 'simulate']);
    });

    // API Key(含 IP 白名單 CRUD)
    Route::middleware('permission:apikeys.view')->group(function (): void {
        Route::get('api-keys', [ApiKeyController::class, 'index']);
        Route::get('api-keys/{apiKey}/whitelist', [WhitelistController::class, 'index']);
    });
    Route::middleware('permission:apikeys.manage')->group(function (): void {
        Route::post('subscriptions/{subscription}/api-keys', [ApiKeyController::class, 'store']);
        Route::delete('api-keys/{apiKey}', [ApiKeyController::class, 'destroy']);
        Route::post('api-keys/{apiKey}/rotate', [ApiKeyController::class, 'rotate']);
        Route::post('api-keys/{apiKey}/whitelist', [WhitelistController::class, 'store']);
        Route::delete('api-keys/{apiKey}/whitelist/{whitelist}', [WhitelistController::class, 'destroy']);
    });

    // 帳單
    Route::middleware('permission:invoices.view')->group(function (): void {
        Route::get('invoices', [InvoiceController::class, 'index']);
        Route::get('invoices/{invoice}', [InvoiceController::class, 'show']);
        Route::get('mock-payment/events', [MockPaymentController::class, 'events']);
    });
    Route::middleware('permission:invoices.manage')->group(function (): void {
        Route::post('invoices/{invoice}/issue', [InvoiceController::class, 'issue']);
        Route::post('invoices/{invoice}/pay', [InvoiceController::class, 'pay']);
        Route::post('invoices/{invoice}/void', [InvoiceController::class, 'void']);
        Route::post('invoices/{invoice}/refund', [InvoiceController::class, 'refund']);
    });

    // 稽核 + 發信紀錄 + 異常事件(檢視 / 處置)
    Route::middleware('permission:audit.view')->group(function (): void {
        Route::get('audit-logs', [AuditLogController::class, 'index']);
        Route::get('notification-logs', [NotificationLogController::class, 'index']);
        Route::get('anomalies', [AnomalyController::class, 'index']);
        Route::post('anomalies/{anomaly}/resolve', [AnomalyController::class, 'resolve']);
    });

    // ---- owner only(不可委派):系統設定、品牌、子管理員管理 ----
    Route::middleware('role:owner')->group(function (): void {
        Route::get('system/settings', [SystemController::class, 'settings']);
        Route::put('system/settings', [SystemController::class, 'updateSettings']);
        Route::post('system/webhook/test', [SystemController::class, 'testWebhook']);

        // 外觀:管理系統 + 會員系統(各有主/副站名 + logo + icon)。
        Route::get('system/appearance', [SystemController::class, 'appearanceAll']);
        Route::put('system/appearance', [SystemController::class, 'updateAppearance']);
        Route::post('system/appearance/image', [SystemController::class, 'uploadAppearanceImage']);
        Route::delete('system/appearance/image', [SystemController::class, 'deleteAppearanceImage']);

        // 子管理員
        Route::get('agents', [AgentController::class, 'index']);
        Route::get('agents/catalog', [AgentController::class, 'catalog']);
        Route::post('agents', [AgentController::class, 'store']);
        Route::put('agents/{agent}/permissions', [AgentController::class, 'updatePermissions']);
        Route::patch('agents/{agent}/status', [AgentController::class, 'updateStatus']);
    });
});
