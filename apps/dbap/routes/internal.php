<?php

use App\Http\Controllers\Internal\EntitlementController;
use App\Http\Controllers\Internal\ReportController;
use App\Http\Controllers\Internal\UsageController;
use Illuminate\Support\Facades\Route;

/*
 * 內部契約端點(CONTRACTS §2)— 僅供 api→dbap,不對外。
 * prefix `internal` + middleware `internal`(X-Internal-Token)在 bootstrap/app.php 套用。
 * 不掛 web 中介層 → 無 CSRF / session。
 */

// §2.1 查資格 fallback(api 快取 miss)。回快照 + 順手回寫 Redis。
Route::get('entitlements/by-key', [EntitlementController::class, 'byKey']);

// §2.2 用量回報(批次,冪等)。
Route::post('usage/batch', [UsageController::class, 'batch']);

// §2.2 本期已落地用量(api 的 Redis 計數器新建 / 遺失後重建用)。
Route::get('usage/period-total', [UsageController::class, 'periodTotal']);

// 統一報錯入口(api / 未來 worker 把錯誤打這裡;dbap 掌管開關 + 節流 + 送 Discord)。
Route::post('report', [ReportController::class, 'store']);
