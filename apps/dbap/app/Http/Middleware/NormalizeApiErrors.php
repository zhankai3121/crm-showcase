<?php

namespace App\Http\Middleware;

use App\Support\ApiErrorEnvelope;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 控制器直接回傳的錯誤回應(response()->json([...], 4xx))補上錯誤契約信封。
 * 用「拋例外」路徑的錯誤由 bootstrap/app.php 的 render 處理,兩邊產出同一個形狀。
 */
class NormalizeApiErrors
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response instanceof JsonResponse && $response->getStatusCode() >= 400) {
            return ApiErrorEnvelope::wrap($request, $response);
        }

        return $response;
    }
}
