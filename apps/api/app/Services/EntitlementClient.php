<?php

namespace App\Services;

use App\Exceptions\UpstreamUnavailable;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * 查資格(CONTRACTS §2.1)。熱路徑直接讀 Redis `ent:{key_hash}`(shared 連線,字面 key);
 * miss 才 fallback 打 dbap /internal/entitlements/by-key(dbap 順手回寫快照)。
 *
 * key_hash = sha256(明文 key) hex,兩 app 一致。
 *
 * **快照過期風暴(B3)**:一把熱門金鑰的快照到期那一瞬間,同時進來的 N 個請求會全部 miss,
 * 全部去打 dbap。所以 miss 時先搶 `ent:lock:{hash}`:搶到的去查,其他人等它寫回快照
 * (最多 1 秒),等不到才自己查。dbap 端的快照 TTL 也有抖動,避免一批金鑰同時到期。
 */
class EntitlementClient
{
    /** 查資格鎖的存活秒數:dbap 查詢逾時是 5 秒,鎖只是協調用,掛掉的持有者 3 秒後自然讓出。 */
    private const LOCK_SECONDS = 3;

    /** 沒搶到鎖時,重讀快照的次數與間隔(20 × 50ms = 最多等 1 秒)。 */
    private const WAIT_ROUNDS = 20;

    private const WAIT_MICROSECONDS = 50_000;

    /**
     * 明文 key → 快照陣列(含注入的 key_hash);無效 / 撤銷 → null。
     *
     * @return array<string, mixed>|null
     *
     * @throws UpstreamUnavailable dbap 不可用(不是「金鑰無效」,呼叫端要回 503)
     */
    public function resolve(string $plainKey): ?array
    {
        $hash = hash('sha256', $plainKey);

        $snap = $this->cached($hash);
        if ($snap !== null) {
            return $snap;
        }

        $lock = "ent:lock:{$hash}";
        // phpredis 原生簽名 set(key, value, options);走 command() 讓靜態分析與執行期看到同一個簽名。
        $acquired = $this->shared()->command('set', [$lock, '1', ['nx', 'ex' => self::LOCK_SECONDS]]) === true;

        if (! $acquired) {
            // 別人正在查這把金鑰:等它寫回快照,不要一起擠去 dbap。
            for ($i = 0; $i < self::WAIT_ROUNDS; $i++) {
                $this->pause();
                $snap = $this->cached($hash);
                if ($snap !== null) {
                    return $snap;
                }
            }

            // 等不到(持有者查到 404、或 dbap 很慢):自己查,不再等。
            return $this->fallback($hash);
        }

        try {
            return $this->fallback($hash);
        } finally {
            $this->shared()->del($lock);
        }
    }

    /** 等下一輪重讀快照。獨立成方法,測試才能不真的睡。 */
    protected function pause(): void
    {
        usleep(self::WAIT_MICROSECONDS);
    }

    /** @return array<string, mixed>|null */
    private function cached(string $hash): ?array
    {
        $raw = $this->shared()->get("ent:{$hash}");
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $snap = json_decode($raw, true);
        if (! is_array($snap)) {
            return null;
        }
        $snap['key_hash'] = $hash;

        return $snap;
    }

    /**
     * dbap fallback 的三態:
     *   200     → 快照
     *   404     → null(dbap 明確說這把金鑰不存在 / 已撤銷)
     *   其他     → UpstreamUnavailable(連不上、逾時、5xx、回應格式怪)
     * 第三種不能當成「金鑰無效」(P1-4)。
     *
     * @return array<string, mixed>|null
     *
     * @throws UpstreamUnavailable
     */
    private function fallback(string $hash): ?array
    {
        $base = rtrim((string) config('services.internal.dbap_url'), '/');
        if ($base === '') {
            return null;
        }

        try {
            $res = Http::timeout(5)
                ->withHeaders(['X-Internal-Token' => (string) config('services.internal.token')])
                ->acceptJson()
                ->get($base.'/internal/entitlements/by-key', ['key_hash' => $hash]);
        } catch (Throwable $e) {
            throw new UpstreamUnavailable('連不上 dbap:'.$e->getMessage(), previous: $e);
        }

        if ($res->status() === 404) {
            return null;
        }

        if (! $res->successful()) {
            throw new UpstreamUnavailable('dbap 查資格回 '.$res->status());
        }

        $snap = $res->json();
        if (! is_array($snap)) {
            throw new UpstreamUnavailable('dbap 查資格回應格式非預期');
        }
        $snap['key_hash'] = $hash;

        return $snap;
    }

    private function shared(): Connection
    {
        return Redis::connection('shared');
    }
}
