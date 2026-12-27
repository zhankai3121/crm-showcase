<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceTwoFactorEnrollment;
use App\Models\Agent;
use App\Services\AuditLogger;
use App\Services\TwoFactorService;
use App\Support\DemoAccountGuard;
use App\Support\LoginGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * 管理員自己的兩步驟驗證(07-資安 C2.2)。三個動作,每個都只動「自己」這個帳號:
 *   start   產生 secret + otpauth URI(此時尚未啟用)
 *   confirm 送對一次驗證碼 → 正式啟用,回傳一次性備援碼
 *   disable 需要目前密碼 + 一組有效驗證碼(只有密碼不夠:密碼外洩時 2FA 才是最後一道)
 */
class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    /** GET /admin/account/2fa — 目前狀態。 */
    public function status(Request $request): JsonResponse
    {
        $agent = $this->agent($request);

        return response()->json([
            'enabled' => $agent->hasTwoFactor(),
            'global_enabled' => EnforceTwoFactorEnrollment::isGlobalEnabled(),
            'confirmed_at' => $agent->totp_confirmed_at,
            'recovery_codes_left' => is_array($agent->totp_recovery_codes) ? count($agent->totp_recovery_codes) : 0,
        ]);
    }

    /** POST /admin/account/2fa — 開始啟用:產生尚未確認的 secret。 */
    public function start(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        DemoAccountGuard::forbidIfLocked((string) $agent->email);
        if ($agent->hasTwoFactor()) {
            throw ValidationException::withMessages(['code' => ['已經啟用了;要換裝置請先停用再重新啟用。']]);
        }

        $secret = $this->twoFactor->generateSecret();
        $agent->forceFill(['totp_secret' => $secret, 'totp_confirmed_at' => null])->save();

        return response()->json([
            // secret 只在啟用流程回這一次(之後 model 的 $hidden 讓它不再出現在任何回應)
            'secret' => $secret,
            'otpauth_uri' => $this->twoFactor->provisioningUri($agent, $secret),
        ]);
    }

    /** PUT /admin/account/2fa — 送對一次驗證碼才算啟用,並發備援碼。 */
    public function confirm(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        DemoAccountGuard::forbidIfLocked((string) $agent->email);
        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);

        if ($agent->totp_secret === null) {
            throw ValidationException::withMessages(['code' => ['請先開始啟用流程。']]);
        }
        if (! $this->twoFactor->verify((string) $agent->totp_secret, $data['code'])) {
            throw ValidationException::withMessages(['code' => ['驗證碼不正確,請確認裝置時間是否準確。']]);
        }

        [$plain, $hashed] = $this->twoFactor->generateRecoveryCodes();
        $agent->forceFill([
            'totp_confirmed_at' => now(),
            'totp_recovery_codes' => $hashed,
        ])->save();

        AuditLogger::record('agent.2fa_enabled', $agent, []);

        // 明文備援碼只回這一次(資料庫存的是雜湊)。
        return response()->json(['recovery_codes' => $plain]);
    }

    /** DELETE /admin/account/2fa — 停用(需目前密碼 + 一組有效驗證碼)。 */
    public function disable(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        DemoAccountGuard::forbidIfLocked((string) $agent->email);
        $data = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        if (! LoginGuard::passwordMatches($data['password'], $agent->password)) {
            throw ValidationException::withMessages(['password' => ['目前密碼錯誤。']]);
        }
        if (! $agent->hasTwoFactor()) {
            throw ValidationException::withMessages(['code' => ['尚未啟用。']]);
        }

        $ok = $this->twoFactor->verify((string) $agent->totp_secret, $data['code'])
            || $this->twoFactor->consumeRecoveryCode($agent, $data['code']);
        if (! $ok) {
            throw ValidationException::withMessages(['code' => ['驗證碼不正確。']]);
        }

        $agent->forceFill([
            'totp_secret' => null,
            'totp_confirmed_at' => null,
            'totp_recovery_codes' => null,
        ])->save();

        AuditLogger::record('agent.2fa_disabled', $agent, []);

        return response()->json(['enabled' => false]);
    }

    private function agent(Request $request): Agent
    {
        $agent = $request->user();
        assert($agent instanceof Agent);

        return $agent;
    }
}
