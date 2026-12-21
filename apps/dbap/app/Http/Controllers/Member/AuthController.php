<?php

namespace App\Http\Controllers\Member;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Services\ActivityLogger;
use App\Services\AuditLogger;
use App\Support\Broker\MemberAccountResolver;
use App\Support\LoginGuard;
use App\Support\SessionRegistry;
use App\Support\SignedInHint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * 會員自助前端(front-member)認證。session cookie(guard member,HttpOnly)。
 * 帳號權威仍是 dbap 的 members 表(鐵則 §1:會員資料只在 dbap)。
 *
 * 憑證不放 localStorage 的理由見 Admin\AuthController。
 */
class AuthController extends Controller
{
    /** POST /member/login */
    public function login(Request $request): JsonResponse
    {
        $cred = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $member = Member::where('email', $cred['email'])->first();

        // 帳號不存在 / 密碼錯 / 未啟用 → 同一句話、同一段耗時(BE-31,避免帳號枚舉)。
        if (! LoginGuard::passwordMatches($cred['password'], $member?->password) || ! $member?->isActive()) {
            LoginGuard::fail();
        }

        // 先登入再 regenerate session id:擋 session fixation。
        SignedInHint::set('member');
        Auth::guard('member')->login($member);
        $request->session()->regenerate();

        return response()->json(['member' => $this->profile($member)]);
    }

    /** POST /member/register — 公開自助註冊(建立 active 會員並直接登入 session)。 */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:members,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'company' => ['nullable', 'string', 'max:255'],
        ]);

        $member = Member::create([
            'name' => trim($data['name']),
            'email' => mb_strtolower(trim($data['email'])),
            'password' => $data['password'],
            'must_change_password' => false,
            'company' => isset($data['company']) && trim((string) $data['company']) !== '' ? trim((string) $data['company']) : null,
            'status' => 'active',
            'invoice_type' => 'b2c',
            'carrier_type' => 'none',
        ]);

        SignedInHint::set('member');
        Auth::guard('member')->login($member);
        $request->session()->regenerate();

        AuditLogger::record('member.self_register', $member, [
            'email' => $member->email,
        ]);
        ActivityLogger::record($member, 'status_change', '會員自助註冊帳號');

        return response()->json(['member' => $this->profile($member)], 201);
    }

    /** GET /member/me */
    public function me(Request $request): JsonResponse
    {
        return response()->json(['member' => $this->profile($this->current($request))]);
    }

    /**
     * PUT /member/account/password — 會員自設新密碼(首登或重置後強制)。
     * 改完清掉 must_change_password,撤銷所有舊 token 並重發。
     */
    public function setPassword(Request $request): JsonResponse
    {
        $member = $this->current($request);

        $data = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $member->forceFill([
            'password' => $data['password'],          // 'hashed' cast 自動雜湊
            'must_change_password' => false,
        ])->save();

        // 改密碼 = 提權事件 → 輪換 session id,並把「其他裝置」的 session 全殺掉
        // (帳號可能已經被別人登入;不撤 session 的話改密碼擋不住他)。
        $request->session()->regenerate();
        SessionRegistry::flushFor('member', $member->id, $request->session()->getId());

        return response()->json(['member' => $this->profile($member)]);
    }

    /** POST /member/logout — 結束 session(伺服器端即時失效)。 */
    public function logout(Request $request): JsonResponse
    {
        SignedInHint::forget('member');
        Auth::guard('member')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    /** 目前登入者。呼叫端都掛在 auth:member 後面,所以必然是 Member。 */
    private function current(Request $request): Member
    {
        $member = $request->user();
        assert($member instanceof Member);

        return $member;
    }

    /** @return array<string, mixed> */
    private function profile(Member $member): array
    {
        return [
            'id' => $member->id,
            'name' => $member->name,
            'email' => $member->email,
            'company' => $member->company,
            'must_change_password' => (bool) $member->must_change_password,
            'google_linked' => app(MemberAccountResolver::class)->isLinked($member),
        ];
    }
}
