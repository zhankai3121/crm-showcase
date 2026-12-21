<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Agent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 指定角色必須先啟用兩步驟驗證才能操作後台(D5,伺服器端關卡)。
 *
 * 後台對全網公開、只靠密碼的話,一組外洩的 owner 密碼就是整個平台。
 * 名單由 AUTH_REQUIRE_2FA_ROLES 決定(預設 owner,空字串 = 不強制)。
 * 未啟用前只放行:看自己 / 登出 / 帳號設定(含啟用 2FA 本身)/ 前端錯誤回報。
 * 前端會把人導到「設定 → 帳號安全」,但真正的關卡在這裡。
 */
class EnforceTwoFactorEnrollment
{
    public function handle(Request $request, Closure $next): Response
    {
        $agent = $request->user();

        if ($agent instanceof Agent && self::requiredFor($agent) && ! $agent->hasTwoFactor() && ! $this->isAllowed($request)) {
            throw new ApiException(
                'TWO_FACTOR_ENROLLMENT_REQUIRED',
                '你的角色必須先啟用兩步驟驗證(設定 → 帳號安全)。',
                403,
            );
        }

        return $next($request);
    }

    /** 這個管理員的角色是否被要求啟用 2FA。 */
    public static function requiredFor(Agent $agent): bool
    {
        /** @var list<string> $roles */
        $roles = config('auth.require_2fa_roles', []);

        return $roles !== [] && $agent->hasAnyRole($roles);
    }

    private function isAllowed(Request $request): bool
    {
        $path = $request->path();

        return str_ends_with($path, '/me')
            || str_ends_with($path, '/logout')
            || str_contains($path, '/account/')
            || str_ends_with($path, '/system/client-errors');
    }
}
