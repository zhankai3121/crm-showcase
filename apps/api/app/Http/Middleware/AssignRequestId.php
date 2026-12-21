<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * 每個請求配一組 request_id(ULID),並且:
 *   1. 放進 log context → 該請求寫的每一行 log 都帶得上它
 *   2. 回應標頭 X-Request-Id → 客服拿使用者截圖上的碼就能撈到完整日誌
 *   3. 錯誤契約(C4.3)的 error.request_id 也用同一組
 *
 * 反代若已帶 X-Request-Id 就沿用(整條鏈路同一組 id),但長度設上限避免被灌爆 log。
 */
class AssignRequestId
{
    public const ATTRIBUTE = 'request_id';

    public const HEADER = 'X-Request-Id';

    public function handle(Request $request, Closure $next): Response
    {
        $inbound = (string) $request->headers->get(self::HEADER, '');
        $id = preg_match('/^[A-Za-z0-9\-_]{8,64}$/', $inbound) === 1
            ? $inbound
            : (string) Str::ulid();

        $request->attributes->set(self::ATTRIBUTE, $id);
        Log::shareContext(['request_id' => $id]);

        $response = $next($request);
        $response->headers->set(self::HEADER, $id);

        return $response;
    }
}
