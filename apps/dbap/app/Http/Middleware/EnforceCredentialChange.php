<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 強制「首次登入必改帳密」為伺服器端邊界(M2)。
 *
 * Agent 帶 must_change_credentials、Member 帶 must_change_password。旗標為 true 時,
 * 除了「看自己 / 登出 / 設定帳密」端點外一律擋 403 —— 前端導轉只是 UI,真正的關卡在這。
 * 掛在已認證(session guard `web`)之後。
 */
class EnforceCredentialChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $mustChange = (bool) ($user->must_change_credentials ?? $user->must_change_password ?? false);

        if ($mustChange && ! $this->isAllowed($request)) {
            return response()->json([
                'error' => 'must_change_credentials',
                'message' => '請先完成首次帳密設定後再操作。',
            ], 403);
        }

        return $next($request);
    }

    /** 未改帳密前仍可存取的端點:看自己、登出、設定帳密。 */
    private function isAllowed(Request $request): bool
    {
        $path = $request->path();

        return str_ends_with($path, '/me')
            || str_ends_with($path, '/logout')
            || str_contains($path, '/account/');
    }
}
