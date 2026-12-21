<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel 的 ThrottleRequests 發的是 X-RateLimit-*(舊慣例);C4.2 要求的是
 * IETF draft 的 RateLimit-Limit / -Remaining / -Reset。兩組一起發,舊客戶端不會壞。
 */
class RateLimitHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        if ($headers->has('X-RateLimit-Limit')) {
            $headers->set('RateLimit-Limit', (string) $headers->get('X-RateLimit-Limit'));
            $headers->set('RateLimit-Remaining', (string) $headers->get('X-RateLimit-Remaining', '0'));
            // Reset 用「還有幾秒」(draft 的 delta-seconds 形式)。Laravel 只在超限時給
            // X-RateLimit-Reset,未超限時不知道視窗何時歸零 → 寧可不發這個標頭,也不要發 0
            // (0 的語意是「現在就重置」,會讓客戶端立刻重試)。
            if ($headers->has('X-RateLimit-Reset')) {
                $headers->set('RateLimit-Reset', (string) max(0, (int) $headers->get('X-RateLimit-Reset') - time()));
            } elseif ($headers->has('Retry-After')) {
                $headers->set('RateLimit-Reset', (string) $headers->get('Retry-After'));
            }
        }

        return $response;
    }
}
