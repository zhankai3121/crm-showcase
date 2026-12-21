<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 保護 api 的 /internal/*(功能 manifest)。只接受帶正確 X-Internal-Token 的 dbap→api 呼叫,不對外。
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
