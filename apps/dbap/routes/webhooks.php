<?php

use App\Http\Controllers\Webhook\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

/*
 * 外部金流 Server-to-Server Webhook(無 CSRF / 無 session,靠閘道驗簽 + 冪等 + 限流保護)。
 * prefix `webhooks`(見 bootstrap/app.php)。
 */
Route::post('payment/{gateway}', [PaymentWebhookController::class, 'handle']);
