<?php

use App\Http\Controllers\Admin\SystemController;
use App\Http\Controllers\Member\ApiKeyController;
use App\Http\Controllers\Member\AuthController;
use App\Http\Controllers\Member\BrokerAuthController;
use App\Http\Controllers\Member\CheckoutController;
use App\Http\Controllers\Member\ClientErrorController;
use App\Http\Controllers\Member\SelfServiceController;
use Illuminate\Support\Facades\Route;

/*
 * 會員自助前端(front-member)API。prefix `member`(見 bootstrap/app.php)。
 * 認證:session cookie(guard member,HttpOnly)+ CSRF。
 */

// CSRF cookie:前端在登入(或任何寫入)之前先打這支拿 XSRF-TOKEN。
Route::get('csrf-cookie', fn () => response()->noContent());

// 登入節流(C4.2):5 次 / 15 分,IP 與帳號各一個桶,任一滿就擋。
Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');

// 公開定價方案、自助註冊與信箱驗證(訪客可先瀏覽已上架方案 → 註冊 → 信箱驗證 → 結帳開通)。
Route::get('public-plans', [CheckoutController::class, 'plans']);
Route::post('register', [AuthController::class, 'register'])->middleware('throttle:member-register');
Route::post('verify-email', [AuthController::class, 'verifyEmail'])->middleware('throttle:login');
Route::post('resend-verification', [AuthController::class, 'resendVerification'])->middleware('throttle:member-register');

// 會員系統外觀(主/副站名 + logo + icon)。公開:登入頁 / 標題 / favicon 認證前就要用。
Route::get('branding', [SystemController::class, 'memberBranding']);

// 使用 Google 登入(經 OAuth broker)。瀏覽器整頁導覽,不是 XHR;已登入時同一條流程 = 綁定。
// 未設定 broker 或來源網域不是 redirect URI 的網域 → 404(見 BrokerLogin)。
Route::middleware('throttle:broker')->group(function (): void {
    Route::get('auth/broker/redirect', [BrokerAuthController::class, 'redirect']);
    Route::get('auth/broker/callback', [BrokerAuthController::class, 'callback']);
});

// must_change:未完成首次改密前,僅放行 me/logout/account/*(M2,伺服器端強制)。
Route::middleware(['auth:member', 'active', 'must_change'])->group(function (): void {
    Route::get('me', [AuthController::class, 'me']);
    Route::put('account/password', [AuthController::class, 'setPassword']);
    Route::delete('account/broker', [BrokerAuthController::class, 'unlink']);
    Route::post('logout', [AuthController::class, 'logout']);
    Route::post('client-errors', [ClientErrorController::class, 'store']);

    // 自助(#8):只讀自己的訂閱 / 用量 / 帳單 / 金鑰(controller 內以 user() 為範圍)。
    Route::get('overview', [SelfServiceController::class, 'overview']);
    Route::get('subscriptions', [SelfServiceController::class, 'subscriptions']);
    Route::get('usage', [SelfServiceController::class, 'usage']);
    Route::get('invoices', [SelfServiceController::class, 'invoices']);
    Route::get('api-keys', [SelfServiceController::class, 'apiKeys']);

    // 自助金鑰管理(D6):範圍一律 user(),別人的金鑰 404;每個生效訂閱最多 N 把。
    Route::post('api-keys', [ApiKeyController::class, 'store']);
    Route::delete('api-keys/{apiKey}', [ApiKeyController::class, 'destroy']);

    // 自助訂閱、升降級(補差額 / 排程降級)、期末取消與恢復、換卡、發票統編載具與假金流收銀台。
    Route::get('plans', [CheckoutController::class, 'plans']);
    Route::get('plans/{plan}/change-preview', [CheckoutController::class, 'changePreview']);
    Route::post('checkout/subscribe', [CheckoutController::class, 'subscribe']);
    Route::post('invoices/{invoice}/checkout', [CheckoutController::class, 'payInvoice']);
    Route::post('subscriptions/{subscription}/cancel', [CheckoutController::class, 'cancelSubscription']);
    Route::post('subscriptions/{subscription}/reactivate', [CheckoutController::class, 'reactivateSubscription']);
    Route::post('subscriptions/{subscription}/schedule-downgrade', [CheckoutController::class, 'scheduleDowngrade']);
    Route::delete('subscriptions/{subscription}/schedule-downgrade', [CheckoutController::class, 'cancelScheduledDowngrade']);
    Route::post('subscriptions/{subscription}/payment-method', [CheckoutController::class, 'startCardUpdate']);
    Route::get('billing-profile', [CheckoutController::class, 'billingProfile']);
    Route::put('billing-profile', [CheckoutController::class, 'updateBillingProfile']);
    Route::get('mock-gateway/transactions/{merchantTradeNo}', [CheckoutController::class, 'showMockTransaction']);
    Route::post('mock-gateway/transactions/{merchantTradeNo}/submit', [CheckoutController::class, 'submitMockTransaction']);
});
