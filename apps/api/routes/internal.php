<?php

use App\Http\Controllers\Internal\ManifestController;
use Illuminate\Support\Facades\Route;

/*
 * 內部端點(dbap→api,X-Internal-Token)。prefix `internal` + VerifyInternalToken 在 bootstrap/app.php 套用。
 * CONTRACTS §2.3。
 */

// 功能 manifest(dbap features:sync 拉這支)。
Route::get('features/manifest', [ManifestController::class, 'index']);
