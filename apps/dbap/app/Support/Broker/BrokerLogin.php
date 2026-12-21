<?php

namespace App\Support\Broker;

use Illuminate\Http\Request;

/**
 * 「使用 Google 登入」此刻能不能用。
 *
 * 除了 config 要填齊,請求的來源還得是 redirect URI 的那個網域:state 與 PKCE verifier 存在
 * 該網域的 session 裡,從別的網域(例如對外的 tunnel 網域,而 broker 只註冊了本機)起跑,
 * callback 會回到另一個網域、必定失敗——那就乾脆不顯示按鈕。
 */
final class BrokerLogin
{
    public static function availableFor(Request $request): bool
    {
        foreach (['base_url', 'client_id', 'client_secret', 'redirect'] as $key) {
            if ((string) config("broker.$key") === '') {
                return false;
            }
        }

        $redirect = parse_url((string) config('broker.redirect'));
        $origin = ($redirect['scheme'] ?? '').'://'.($redirect['host'] ?? '').(isset($redirect['port']) ? ':'.$redirect['port'] : '');

        return strcasecmp($origin, $request->getSchemeAndHttpHost()) === 0;
    }
}
