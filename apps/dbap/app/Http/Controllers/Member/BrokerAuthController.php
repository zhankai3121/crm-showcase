<?php

namespace App\Http\Controllers\Member;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Support\Broker\BrokerLogin;
use App\Support\Broker\LinkRefused;
use App\Support\Broker\MemberAccountResolver;
use App\Support\SignedInHint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;
use Throwable;

/**
 * 會員「使用 Google 登入」(經自架 OAuth broker)。redirect / callback 是瀏覽器整頁導覽
 * (經 front-member 反代進來),結果以轉址 + ?broker_error=<代碼> 帶回前端;綁定規則見
 * MemberAccountResolver。已登入時走同一條流程 = 綁定到自己。
 */
class BrokerAuthController extends Controller
{
    /** 換 code / 讀身分失敗(broker 掛了、state 不符、使用者在 broker 取消…)。 */
    private const SIGN_IN_FAILED = 'SIGN_IN_FAILED';

    /** GET /member/auth/broker/redirect */
    public function redirect(Request $request): SymfonyRedirectResponse
    {
        abort_unless(BrokerLogin::availableFor($request), 404);

        return Socialite::driver('broker')->redirect();
    }

    /** GET /member/auth/broker/callback */
    public function callback(Request $request, MemberAccountResolver $resolver): RedirectResponse
    {
        abort_unless(BrokerLogin::availableFor($request), 404);

        $current = Auth::guard('member')->user();

        try {
            $identity = Socialite::driver('broker')->user();
        } catch (Throwable $e) {
            // 只記失敗類型:code、token、身分資料都不能進 log。
            Log::warning('broker_sign_in_failed', ['reason' => class_basename($e)]);

            return $this->refused($current, self::SIGN_IN_FAILED);
        }

        try {
            $member = $resolver->resolve($identity, $current);
        } catch (LinkRefused $e) {
            Log::info('broker_link_refused', ['reason' => $e->reason]);

            return $this->refused($current, $e->reason);
        }

        if ($current !== null) {
            return redirect('/?broker=linked');
        }

        // 與密碼登入同一道門:非 active 不放行。
        if (! $member->isActive()) {
            return $this->refused(null, LinkRefused::INACTIVE);
        }

        // 先登入再 regenerate session id:擋 session fixation。
        SignedInHint::set('member');
        Auth::guard('member')->login($member);
        $request->session()->regenerate();

        return redirect('/');
    }

    /** DELETE /member/account/broker — 解除自己的 Google 綁定。 */
    public function unlink(Request $request, MemberAccountResolver $resolver): JsonResponse
    {
        $member = $request->user();
        assert($member instanceof Member);

        try {
            $resolver->unlink($member);
        } catch (LinkRefused $e) {
            throw new ApiException($e->reason, '這是你唯一的登入方式,請先設定密碼再解除綁定。', 422);
        }

        return response()->json(['ok' => true]);
    }

    private function refused(?Member $current, string $reason): RedirectResponse
    {
        return redirect(($current !== null ? '/' : '/login').'?broker_error='.$reason);
    }
}
