<?php

namespace App\Http\Middleware;

use App\Support\V1Error;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 對外 API 的請求內容上限(D3)。
 *
 * 計量是依輸入算的(字數 / 分鐘…):沒有上限的話,一個 20 MB 的 text 會被計成兩千萬字——
 * 客戶收到天價帳單,或是被拿來把 php-fpm 的記憶體吃光。nginx 在前面也擋一次
 * (docker/nginx/app.conf 的 location /v1/),這一層擋的是繞過 nginx 的情況
 * (開發環境直連、chunked 傳輸沒有 Content-Length)。
 */
class LimitRequestBody
{
    /** 1 MB。要傳更大的東西(音檔、影片)請走 URL,不要塞進 JSON。 */
    public const MAX_BYTES = 1_048_576;

    public function handle(Request $request, Closure $next): Response
    {
        $declared = (int) $request->headers->get('Content-Length', '0');

        if ($declared > self::MAX_BYTES || strlen((string) $request->getContent()) > self::MAX_BYTES) {
            return V1Error::make($request, 'payload_too_large', 413);
        }

        return $next($request);
    }
}
