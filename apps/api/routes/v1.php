<?php

use App\Http\Controllers\V1\FeatureController;
use App\Http\Controllers\V1\JobController;
use Illuminate\Support\Facades\Route;

/*
 * 公開 API(訂閱戶,帶 API key)。prefix `v1` + AuthenticateApiKey 在 bootstrap/app.php 套用。
 * CONTRACTS §4。
 */

// 查非同步結果(放在 {feature} 之前;GET 與 POST 方法不同,不會衝突)。
Route::get('jobs/{job}', [JobController::class, 'show']);

// 功能呼叫:POST /v1/{feature}。
Route::post('{feature}', [FeatureController::class, 'invoke']);
