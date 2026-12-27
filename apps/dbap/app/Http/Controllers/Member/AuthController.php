<?php

namespace App\Http\Controllers\Member;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Services\ActivityLogger;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Services\Payment\MockPaymentGateway;
use App\Support\Broker\MemberAccountResolver;
use App\Support\DemoAccountGuard;
use App\Support\LoginGuard;
use App\Support\SessionRegistry;
use App\Support\SignedInHint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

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

        // 未完成信箱驗證的自助註冊帳號不得登入。
        if (! $member->isEmailVerified()) {
            throw new ApiException('EMAIL_NOT_VERIFIED', '此帳號尚未完成電子郵件驗證,請先輸入信箱驗證碼。', 403);
        }

        // 先登入再 regenerate session id:擋 session fixation。
        SignedInHint::set('member');
        Auth::guard('member')->login($member);
        $request->session()->regenerate();

        return response()->json(['member' => $this->profile($member)]);
    }

    /**
     * POST /member/register — 公開自助註冊(需完成信箱 6 碼驗證後才建立登入 session)。
     * 若相同 email 曾有未驗證紀錄,直接覆寫並重發驗證碼,防止攻擊者搶註他人信箱。
     */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'company' => ['nullable', 'string', 'max:255'],
        ]);

        $email = mb_strtolower(trim($data['email']));
        $existing = Member::where('email', $email)->first();

        if ($existing !== null && $existing->isEmailVerified()) {
            throw ValidationException::withMessages(['email' => ['此電子郵件已被註冊。']]);
        }

        $code = $this->generateVerificationCode();
        $attrs = [
            'name' => trim($data['name']),
            'email' => $email,
            'email_verified_at' => null,
            'email_verification_code_hash' => hash('sha256', $code),
            'email_verification_expires_at' => Carbon::now()->addMinutes(30),
            'password' => $data['password'],
            'must_change_password' => false,
            'company' => isset($data['company']) && trim((string) $data['company']) !== '' ? trim((string) $data['company']) : null,
            'status' => 'active',
            'invoice_type' => 'b2c',
            'carrier_type' => 'none',
        ];

        $member = $existing !== null ? tap($existing)->update($attrs) : Member::create($attrs);

        $this->sendVerificationEmail($member, $code);

        AuditLogger::record('member.self_register_pending', $member, ['email' => $member->email]);
        ActivityLogger::record($member, 'status_change', '會員自助註冊(待信箱驗證)');

        $payload = [
            'requires_verification' => true,
            'email' => $member->email,
            'message' => '驗證碼已寄至您的信箱,請於 30 分鐘內輸入 6 位數驗證碼完成註冊。',
        ];
        if (MockPaymentGateway::isEnabled()) {
            $payload['sandbox_verification_code'] = $code;
        }

        return response()->json($payload, 201);
    }

    /** POST /member/verify-email — 驗證 6 位數信箱驗證碼並自動建立登入 session。 */
    public function verifyEmail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email'],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        $email = mb_strtolower(trim($data['email']));
        $member = Member::where('email', $email)->first();

        if ($member === null
            || $member->isEmailVerified()
            || $member->email_verification_code_hash === null
            || $member->email_verification_expires_at === null
            || $member->email_verification_expires_at->isPast()
            || ! hash_equals($member->email_verification_code_hash, hash('sha256', $data['code']))) {
            return response()->json(['message' => '驗證碼無效或已過期,請重新寄送驗證碼。'], 422);
        }

        $member->update([
            'email_verified_at' => Carbon::now(),
            'email_verification_code_hash' => null,
            'email_verification_expires_at' => null,
        ]);

        SignedInHint::set('member');
        Auth::guard('member')->login($member);
        $request->session()->regenerate();

        AuditLogger::record('member.email_verified', $member, ['email' => $member->email]);
        ActivityLogger::record($member, 'status_change', '完成電子郵件驗證並啟用帳號');

        return response()->json(['member' => $this->profile($member)]);
    }

    /** POST /member/resend-verification — 重新寄送 6 碼信箱驗證碼(防帳號枚舉,固定回 200)。 */
    public function resendVerification(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email'],
        ]);

        $email = mb_strtolower(trim($data['email']));
        $member = Member::where('email', $email)->whereNull('email_verified_at')->first();

        $payload = [
            'ok' => true,
            'message' => '若該信箱尚未完成驗證,系統已重新寄出 6 位數驗證碼。',
        ];

        if ($member !== null) {
            $code = $this->generateVerificationCode();
            $member->update([
                'email_verification_code_hash' => hash('sha256', $code),
                'email_verification_expires_at' => Carbon::now()->addMinutes(30),
            ]);
            $this->sendVerificationEmail($member, $code);

            if (MockPaymentGateway::isEnabled()) {
                $payload['sandbox_verification_code'] = $code;
            }
        }

        return response()->json($payload);
    }

    private function generateVerificationCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function sendVerificationEmail(Member $member, string $code): void
    {
        NotificationService::notifyMember(
            $member,
            'member.email_verification',
            '請驗證您的電子郵件',
            [
                "您的註冊驗證碼為:{$code}",
                '驗證碼將於 30 分鐘內有效;若這不是您本人操作,請忽略此信。',
            ],
            ['expires_minutes' => 30],
        );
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
        DemoAccountGuard::forbidIfLocked((string) $member->email);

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
