<?php

namespace App\Http\Middleware;

use App\Models\Agent;
use App\Models\Member;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 停用的帳號不得繼續使用已建立的 session(07-資安 SEC-11)。
 *
 * 停權時我們會主動撤銷對方的 session(SessionRegistry),但那是「一個動作」——
 * 只要有任何路徑改了 status 而沒撤 session(直接改資料庫、之後新增的匯入流程、
 * 漏改的程式碼),那個 session 就會一直有效到過期。這一層讓「停用」在每個請求上都成立。
 */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (($user instanceof Agent || $user instanceof Member) && ! $user->isActive()) {
            // 一併把 session 收掉,避免每個請求都重跑一次這段。
            Auth::guard($user instanceof Agent ? 'web' : 'member')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(401, '此帳號已停用,請聯絡管理員。');
        }

        return $next($request);
    }
}
