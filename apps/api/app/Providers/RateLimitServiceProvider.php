<?php

namespace App\Providers;

use App\Support\V1Error;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * 對外 API 的兩層限流(D4)。計數存 cache(= Redis),多個 php-fpm 共用。
 *
 *   v1-ip  :每 IP,擋在金鑰驗證「之前」。只為了擋垃圾(亂打金鑰 → 每次快照 miss → 打爆 dbap),
 *            所以給得很寬:B2B 客戶常常整間公司共用一個 NAT 出口,太緊會互相拖累。
 *   v1-key :每把金鑰,擋在金鑰驗證「之後」。真正的「這個客戶打太快」在這裡判斷。
 *
 * 方案上的 rate_limit_per_min 仍是每個功能各自的細粒度限制(UsageMeter::rateLimit)。
 */
class RateLimitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('v1-ip', fn (Request $request) => $this->limit(
            (int) config('services.v1.ip_rate_per_min', 600),
            'v1-ip:'.$request->ip(),
        ));

        RateLimiter::for('v1-key', function (Request $request) {
            $snapshot = $request->attributes->get('snapshot');
            $keyId = is_array($snapshot) ? ($snapshot['api_key_id'] ?? null) : null;

            return $this->limit(
                (int) config('services.v1.key_rate_per_min', 600),
                'v1-key:'.($keyId ?? 'ip:'.$request->ip()),
            );
        });
    }

    /** 超限回應走 v1 的錯誤形狀(error 仍是字串代碼),並帶 Retry-After 讓客戶端退避。 */
    private function limit(int $perMinute, string $by): Limit
    {
        return Limit::perMinute(max(1, $perMinute))
            ->by($by)
            ->response(function (Request $request, array $headers) {
                $response = V1Error::make($request, 'rate_limited', 429);
                foreach ($headers as $name => $value) {
                    $response->headers->set((string) $name, (string) $value);
                }

                return $response;
            });
    }
}
