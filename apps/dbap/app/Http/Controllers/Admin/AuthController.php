<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceTwoFactorEnrollment;
use App\Models\Agent;
use App\Services\TwoFactorService;
use App\Support\DemoAccountGuard;
use App\Support\LoginGuard;
use App\Support\SessionRegistry;
use App\Support\SignedInHint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * 管理員認證(session cookie,guard web)。
 *
 * 為什麼不是 Bearer token:token 只能放在 JS 讀得到的地方(localStorage / 記憶體),
 * 一個 XSS 就能整包偷走並在別處重放。session id 放 HttpOnly cookie,JS 讀不到,
 * 而且伺服器端可即時撤銷。代價是要防 CSRF —— 由 admin 群組的 ValidateCsrfToken 處理。
 */
class AuthController extends Controller
{
    /** 「密碼過了、還差 2FA」的待驗票放在 session 的這個鍵。 */
    private const PENDING_KEY = 'auth.2fa_pending';

    /** 待驗票有效時間(分鐘)。 */
    private const PENDING_MINUTES = 5;

    /** POST /admin/login */
    public function login(Request $request): JsonResponse
    {
        // 帳號可以是 email,也可以是純帳號字串(如預設的 admin)→ 不強制 email 格式。
        $cred = $request->validate([
            'email' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $agent = Agent::where('email', $cred['email'])->first();

        // 帳號不存在 / 密碼錯 / 已停用 → 同一句話、同一段耗時(BE-31,避免帳號枚舉)。
        if (! LoginGuard::passwordMatches($cred['password'], $agent?->password) || ! $agent?->isActive()) {
            LoginGuard::fail();
        }

        // 全站 2FA 啟用且帳號已綁定:密碼只是第一步,這裡**不建立登入狀態**,只在 session 裡放一張
        // 短效的待驗票(agent id + 到期時間)。全站關閉時直接跳過 2FA(保留既有綁定資料)。
        if (EnforceTwoFactorEnrollment::isGlobalEnabled() && $agent->hasTwoFactor()) {
            $request->session()->regenerate();   // 待驗階段也換 id,擋 fixation
            $request->session()->put(self::PENDING_KEY, [
                'agent_id' => $agent->id,
                'expires_at' => now()->addMinutes(self::PENDING_MINUTES)->getTimestamp(),
            ]);

            return response()->json(['two_factor_required' => true]);
        }

        return $this->establishSession($request, $agent);
    }

    /**
     * POST /admin/login/2fa — 送出驗證碼(或備援碼)完成登入。
     *
     * 節流很重要:6 位數只有一百萬種組合,沒有節流的話暴力破解是分鐘級的事
     *(路由上掛的是 login 桶,見 routes/admin.php)。
     */
    public function loginTwoFactor(Request $request, TwoFactorService $twoFactor): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
        ]);

        /** @var array{agent_id: int, expires_at: int}|null $pending */
        $pending = $request->session()->get(self::PENDING_KEY);
        if ($pending === null || $pending['expires_at'] < now()->getTimestamp()) {
            $request->session()->forget(self::PENDING_KEY);
            throw ValidationException::withMessages(['code' => ['驗證階段已逾時,請重新登入。']]);
        }

        $agent = Agent::find($pending['agent_id']);
        if ($agent === null || ! $agent->isActive() || ! EnforceTwoFactorEnrollment::isGlobalEnabled() || ! $agent->hasTwoFactor()) {
            $request->session()->forget(self::PENDING_KEY);
            LoginGuard::fail();
        }

        $ok = $twoFactor->verify((string) $agent->totp_secret, $data['code'])
            || $twoFactor->consumeRecoveryCode($agent, $data['code']);

        if (! $ok) {
            throw ValidationException::withMessages(['code' => ['驗證碼不正確。']]);
        }

        $request->session()->forget(self::PENDING_KEY);

        return $this->establishSession($request, $agent);
    }

    /** 真正建立登入狀態。 */
    private function establishSession(Request $request, Agent $agent): JsonResponse
    {
        // 先建 session 再 regenerate:換掉登入前那組 session id,擋 session fixation
        // (攻擊者先讓受害者用一組已知 id,受害者登入後那組 id 就變成有效憑證)。
        SignedInHint::set('web');
        Auth::guard('web')->login($agent);
        $request->session()->regenerate();

        return response()->json(['agent' => $this->profile($agent)]);
    }

    /** GET /admin/me */
    public function me(Request $request): JsonResponse
    {
        return response()->json(['agent' => $this->profile($this->current($request))]);
    }

    /**
     * PUT /admin/account/setup — 首次登入設定自己的帳號 + 密碼。
     * 改完清掉 must_change_credentials,撤銷所有舊 token 並重發(帳號可能變了)。
     */
    public function setupCredentials(Request $request): JsonResponse
    {
        $agent = $this->current($request);
        DemoAccountGuard::forbidIfLocked((string) $agent->email);

        $data = $request->validate([
            'account' => ['required', 'string', 'max:255', Rule::unique('agents', 'email')->ignore($agent->id)],
            'name' => ['nullable', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $agent->forceFill([
            'email' => $data['account'],
            'name' => ($data['name'] ?? null) ?: $data['account'],   // 沒填顯示名稱就用帳號(header 才不會還顯示 Admin)
            'password' => $data['password'],               // 'hashed' cast 自動雜湊
            'must_change_credentials' => false,
        ])->save();

        // 提權 / 改密碼時輪換 session id(同樣是 fixation 防護)。
        $request->session()->regenerate();
        SessionRegistry::flushFor('web', $agent->id, $request->session()->getId());

        return response()->json(['agent' => $this->profile($agent)]);
    }

    /** PUT /admin/account/password — 已登入管理員變更自己的密碼(需驗目前密碼)。 */
    public function changePassword(Request $request): JsonResponse
    {
        $agent = $this->current($request);
        DemoAccountGuard::forbidIfLocked((string) $agent->email);

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ]);

        if (! Hash::check($data['current_password'], (string) $agent->password)) {
            throw ValidationException::withMessages(['current_password' => ['目前密碼錯誤。']]);
        }

        $agent->forceFill(['password' => $data['password']])->save();

        // 改密碼 = 「把其他人踢掉」的主要手段(帳號可能已經被別人登入)。
        // 保留自己這一組,避免改完密碼馬上被自己登出(SEC-11)。
        $request->session()->regenerate();
        $killed = SessionRegistry::flushFor('web', $agent->id, $request->session()->getId());

        return response()->json(['ok' => true, 'sessions_revoked' => $killed]);
    }

    /** POST /admin/logout — 結束 session(伺服器端即時失效)。 */
    public function logout(Request $request): JsonResponse
    {
        SignedInHint::forget('web');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    /** 目前登入者。呼叫端都掛在 auth:web 後面,所以必然是 Agent。 */
    private function current(Request $request): Agent
    {
        $agent = $request->user();
        assert($agent instanceof Agent);

        return $agent;
    }

    /** @return array<string, mixed> */
    private function profile(Agent $agent): array
    {
        return [
            'id' => $agent->id,
            'name' => $agent->name,
            'email' => $agent->email,
            'roles' => $agent->getRoleNames(),
            'permissions' => $agent->getAllPermissions()->pluck('name'),
            'must_change_credentials' => (bool) $agent->must_change_credentials,
            'two_factor_enabled' => $agent->hasTwoFactor(),
            'two_factor_required' => EnforceTwoFactorEnrollment::requiredFor($agent),
            'account_locked' => DemoAccountGuard::isLocked((string) $agent->email),
        ];
    }
}
