<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 保護 /internal/*(CLAUDE §6 鐵則4):只接受帶正確 X-Internal-Token 的 api→dbap 內部呼叫,不對外。
 * 用 hash_equals 做定時比較,避免 timing attack。
 */
class VerifyInternalToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.internal.token');
        $provided = (string) $request->header('X-Internal-Token', '');

        if ($expected === '' || ! hash_equals($expected, $provided)) {
            abort(401, 'Invalid internal token.');
        }

        return $next($request);
    }
}
