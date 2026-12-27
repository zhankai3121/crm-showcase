<?php

namespace App\Http\Middleware;

use App\Models\Agent;
use App\Models\SystemSetting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 全站統一兩步驟驗證設定。
 *
 * 由 system_settings 的 admin_2fa_enabled 控制(預設關閉,owner 可於系統設定開關):
 *   - 開啟時:已綁定 2FA 的管理員登入時須輸入驗證碼;未綁定者不封鎖後台操作,可至帳號安全自行綁定。
 *   - 關閉時:所有管理員登入皆跳過 2FA 驗證(既有綁定資料保留)。
 */
class EnforceTwoFactorEnrollment
{
    public const SETTING_KEY = 'admin_2fa_enabled';

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /** 全站後台 2FA 總開關是否啟用(預設關閉)。 */
    public static function isGlobalEnabled(): bool
    {
        return SystemSetting::getBool(self::SETTING_KEY, false);
    }

    /** 是否強制鎖定未綁定 2FA 的管理員(已改為不封鎖後台操作)。 */
    public static function requiredFor(Agent $agent): bool
    {
        return false;
    }
}
