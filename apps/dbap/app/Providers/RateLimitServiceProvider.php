<?php

namespace App\Providers;

use App\Support\ApiErrorEnvelope;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * 限流桶(04-後端 C4.2 / BE-40)。計數存共享儲存(cache = Redis),多實例部署才算數。
 *
 * 鍵的選擇:純 IP 會誤傷同一間公司出口的使用者,純帳號擋不住換帳號的自動化——
 * 所以登入同時用兩個桶(IP 一個、帳號一個),任一滿就擋。
 */
class RateLimitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 後台 API:120 / 分 / 管理員(未登入的請求以 IP 計)。
        RateLimiter::for('admin-api', fn (Request $request) => [
            $this->limit(Limit::perMinute(120)->by('admin:'.($request->user()?->getAuthIdentifier() ?? $request->ip()))),
        ]);

        // 會員自助:60 / 分 / 會員。
        RateLimiter::for('member-api', fn (Request $request) => [
            $this->limit(Limit::perMinute(60)->by('member:'.($request->user()?->getAuthIdentifier() ?? $request->ip()))),
        ]);

        // 登入:5 次 / 15 分 / IP,同時 5 次 / 15 分 / 帳號。
        // 這是「請求數」而非「失敗數」:以失敗數計時,攻擊者只要偶爾成功一次就能洗掉計數。
        RateLimiter::for('login', fn (Request $request) => [
            $this->limit(Limit::perMinutes(15, 5)->by('login-ip:'.$request->ip())),
            $this->limit(Limit::perMinutes(15, 5)->by('login-id:'.mb_strtolower((string) $request->input('email')))),
        ]);

        // Google 登入(broker redirect / callback):20 / 分 / IP。每次都會打到 broker,未登入也能觸發。
        RateLimiter::for('broker', fn (Request $request) => [
            $this->limit(Limit::perMinute(20)->by('broker-ip:'.$request->ip())),
        ]);

        // 重設密碼(會寄信 = 真金白銀 + 可被當寄信跳板):3 / 小時 / 目標帳號,20 / 小時 / 操作者。
        RateLimiter::for('password-reset', fn (Request $request) => [
            $this->limit(Limit::perHour(3)->by('pwreset-target:'.$this->routeKey($request, 'member'))),
            $this->limit(Limit::perHour(20)->by('pwreset-actor:'.($request->user()?->getAuthIdentifier() ?? $request->ip()))),
        ]);

        // 金流 Webhook(無 session/CSRF,靠驗簽保護):120 / 分 / IP,防未認證洪水。
        RateLimiter::for('payment-webhook', fn (Request $request) => [
            $this->limit(Limit::perMinute(120)->by('payment-webhook:'.$request->ip())),
        ]);

        // 會員自助註冊:5 次 / 15 分 / IP,防大量假帳號註冊。
        RateLimiter::for('member-register', fn (Request $request) => [
            $this->limit(Limit::perMinutes(15, 5)->by('member-register:'.$request->ip())),
        ]);
    }

    /** 取路由參數的主鍵(可能是 Model 也可能還沒 bind 成 Model 的字串)。 */
    private function routeKey(Request $request, string $name): string
    {
        $value = $request->route($name);

        return $value instanceof Model ? (string) $value->getKey() : (string) $value;
    }

    /** 超限回應也走錯誤契約(C4.3),並帶 Retry-After 讓客戶端能指數退避。 */
    private function limit(Limit $limit): Limit
    {
        return $limit->response(function (Request $request, array $headers) {
            $response = ApiErrorEnvelope::make($request, 429, '操作太頻繁,請稍後再試。', 'RATE_LIMITED');
            // ThrottleRequests 給的是 int(Retry-After / X-RateLimit-*),HeaderBag 只吃字串。
            foreach ($headers as $name => $value) {
                $response->headers->set((string) $name, (string) $value);
            }

            // 429 是由例外拋出的,不會再經過 RateLimitHeaders 中介層 → 這裡直接補 draft 標頭。
            $response->headers->set('RateLimit-Limit', (string) ($headers['X-RateLimit-Limit'] ?? ''));
            $response->headers->set('RateLimit-Remaining', '0');
            $response->headers->set('RateLimit-Reset', (string) ($headers['Retry-After'] ?? '0'));

            return $response;
        });
    }
}
