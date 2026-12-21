<?php

namespace App\Support;

use Illuminate\Support\Facades\Cookie;

/**
 * 「這個瀏覽器剛才登入過」的提示 cookie。
 *
 * 真正的憑證是 HttpOnly 的 session cookie,JS 讀不到——這也表示前端沒辦法自己判斷
 * 「要不要打 /me」,每次冷啟動都得先送一個註定 401 的請求。這支 cookie 只放 '1',
 * 沒有任何憑證意義(偽造它最多讓自己多收到一個 401),但省掉那次無謂往返。
 *
 * 每個 guard 一支:cookie 不分埠號,開發環境兩個前端同在 localhost,
 * 共用一支的話管理端登入會讓會員端也去打註定 401 的 /me。
 */
final class SignedInHint
{
    /** @var list<string> 給 bootstrap/app.php 的 encryptCookies 例外清單用(JS 要讀得到)。 */
    public const NAMES = ['crm_signed_in_web', 'crm_signed_in_member'];

    public static function name(string $guard): string
    {
        return 'crm_signed_in_'.$guard;
    }

    public static function set(string $guard): void
    {
        // httpOnly = false:就是要讓 JS 讀得到。secure 交給 session.secure 的同一組設定。
        Cookie::queue(Cookie::make(
            name: self::name($guard),
            value: '1',
            minutes: (int) config('session.lifetime'),
            path: config('session.path'),
            domain: config('session.domain'),
            secure: (bool) config('session.secure'),
            httpOnly: false,
            sameSite: config('session.same_site'),
        ));
    }

    public static function forget(string $guard): void
    {
        Cookie::queue(Cookie::forget(self::name($guard), config('session.path'), config('session.domain')));
    }
}
