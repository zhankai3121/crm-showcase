<?php

namespace App\Services;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;

/**
 * 即時用量計數 + rate limit(CONTRACTS §2.1 / §3)。走 shared 連線(字面 key,與 dbap 共享 DB)。
 *   use:{sub}:{feature}:{period_start}  本期累計用量(api 寫)
 *   rl:{api_key_id}:{feature}           每分鐘 rate limit 視窗(api 寫)
 */
class UsageMeter
{
    /** rate limit 視窗長度(秒)。 */
    private const RATE_WINDOW = 60;

    /**
     * INCRBY + 「沒有 TTL 才設 TTL」,放在同一顆 Lua script 裡(P1-3)。
     *
     * 分成兩句下(INCR 然後 EXPIRE)時,程序在中間死掉就留下一把永不過期的 key:
     * `rl:*` 代表那支金鑰的那個功能**永久被限流**(計數只增不減),要人工進 Redis 刪 key 才解;
     * `use:*` 則是記憶體洩漏。判斷條件用 `TTL < 0` 而非「計數剛好等於這次的量」,
     * 所以連「先前漏設 TTL」的舊 key 也會被補上(自我修復)。
     */
    private const INCR_WITH_TTL = <<<'LUA'
        local total = redis.call('INCRBY', KEYS[1], ARGV[1])
        if redis.call('TTL', KEYS[1]) < 0 then
            redis.call('EXPIRE', KEYS[1], ARGV[2])
        end
        return total
        LUA;

    /**
     * 預留用量:INCRBY + 補 TTL,並回報這把 key 是不是這次才建立的(B4)。
     * 回傳 {total, created}。created = 1 代表這期的計數器剛出現——可能是新的一期,
     * 也可能是 Redis 重啟 / 被清掉之後重建,呼叫端要去 dbap 拿已落地的用量補上。
     * EXISTS 與 INCRBY 在同一顆 script 裡,併發的第一批請求只有一個會看到 created = 1。
     */
    private const RESERVE = <<<'LUA'
        local created = 0
        if redis.call('EXISTS', KEYS[1]) == 0 then
            created = 1
        end
        local total = redis.call('INCRBY', KEYS[1], ARGV[1])
        if redis.call('TTL', KEYS[1]) < 0 then
            redis.call('EXPIRE', KEYS[1], ARGV[2])
        end
        return {total, created}
        LUA;

    /**
     * DECRBY 後夾回 0。夾的時候用 `SET ... KEEPTTL`(Redis ≥ 6):
     * 普通 SET 會把 TTL 清掉,那把 key 就永遠留在 Redis 裡。
     * key 本來不存在(預留的 key 已過期才來回退)時 DECRBY 會憑空造出一把沒有 TTL 的負值 key,
     * 這種直接 DEL——它沒有任何資訊,留著就是一把永久 key。
     */
    private const DECR_CLAMPED = <<<'LUA'
        local total = redis.call('DECRBY', KEYS[1], ARGV[1])
        if total < 0 then
            if redis.call('TTL', KEYS[1]) < 0 then
                redis.call('DEL', KEYS[1])
            else
                redis.call('SET', KEYS[1], 0, 'KEEPTTL')
            end
            return 0
        end
        return total
        LUA;

    public function __construct(private readonly UsageTotalsClient $totals) {}

    private function shared(): Connection
    {
        return Redis::connection('shared');
    }

    /**
     * 跑一顆 Lua script,回傳整數結果。
     *
     * 用 `command('eval', ...)`(= phpredis 原生參數順序 script/args/numKeys)而不是
     * `->eval($script, $numKeys, ...)`:Laravel 的包裝把參數順序改成 Predis 的樣子,
     * 與靜態分析看到的 phpredis 擴充簽名對不上。走 command() 兩邊一致,且仍經過
     * Laravel 連線(事件 / 斷線重連)。
     *
     * 注意 phpredis 不會幫 Lua 的 KEYS 套 key prefix——shared 連線的 prefix 是空字串,
     * 所以這裡的 key 就是字面值(CONTRACTS §3)。
     *
     * @param  list<int|string>  $args
     */
    private function runScript(string $script, string $key, array $args): int
    {
        return (int) $this->shared()->command('eval', [$script, [$key, ...$args], 1]);
    }

    private function useKey(int $sub, string $feature, string $periodStart): string
    {
        return "use:{$sub}:{$feature}:{$periodStart}";
    }

    /**
     * 原子預留用量:先 INCRBY 再回傳本期新累計(M4:避免 read-then-write 競態超賣硬上限)。
     * 首次建立設 TTL 到期末 + 1 天 buffer。
     * 呼叫端在硬上限超過時須 release() 回退這次預留;呼叫失敗(功能執行失敗)亦須 release()。
     *
     * 計數器是這次才建立的 → 以 dbap 已落地的本期用量為底補上(B4:Redis 遺失後不會把整期配額還給客戶)。
     * 已知限制:api 端還沒 flush 的用量(最多約一分鐘)與執行中的 async 工作不在底數裡。
     */
    public function reserve(int $sub, string $feature, string $periodStart, string $periodEnd, int $units): int
    {
        $key = $this->useKey($sub, $feature, $periodStart);
        $ttl = max(60, Carbon::parse($periodEnd)->addDay()->timestamp - Carbon::now()->timestamp);

        $result = $this->shared()->command('eval', [self::RESERVE, [$key, $units, $ttl], 1]);
        $total = is_array($result) ? (int) ($result[0] ?? 0) : 0;
        $created = is_array($result) && (int) ($result[1] ?? 0) === 1;

        if ($created) {
            $baseline = $this->totals->periodTotal($sub, $feature, $periodStart);
            if ($baseline !== null && $baseline > 0) {
                $total = (int) $this->shared()->incrby($key, $baseline);
            }
        }

        return $total;
    }

    /** 回退先前的預留(超過硬上限 / 功能執行失敗 → 不計入本期用量)。DECRBY 後不讓計數為負。 */
    public function release(int $sub, string $feature, string $periodStart, int $units): void
    {
        if ($units <= 0) {
            return;
        }
        $this->runScript(self::DECR_CLAMPED, $this->useKey($sub, $feature, $periodStart), [$units]);
    }

    /**
     * rate limit:每分鐘視窗。回 0 = 通過;>0 = 超限,值為 Retry-After 秒數。
     * limit 為 null → 不限(回 0)。
     */
    public function rateLimit(int $apiKeyId, string $feature, ?int $limit): int
    {
        if ($limit === null || $limit <= 0) {
            return 0;
        }

        $key = "rl:{$apiKeyId}:{$feature}";
        $n = $this->runScript(self::INCR_WITH_TTL, $key, [1, self::RATE_WINDOW]);

        if ($n > $limit) {
            $ttl = (int) $this->shared()->ttl($key);

            return $ttl > 0 ? $ttl : self::RATE_WINDOW;
        }

        return 0;
    }
}
