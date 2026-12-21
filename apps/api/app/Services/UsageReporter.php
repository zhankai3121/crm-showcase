<?php

namespace App\Services;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * 用量回報(CONTRACTS §2.2)。計費依據由 dbap 寫入 usage_records。
 * api 先把每筆 push 進 Redis list(api 自己的連線),由 `usage:flush`(排程每分鐘)批次 POST 到 dbap。
 * 失敗呼叫也記(status=failed,dbap 預設不計費,但留紀錄)。
 */
class UsageReporter
{
    private const PENDING = 'usage:pending';

    /** 送出中的紀錄:從 pending 原子搬過來,確認 dbap 收下才移除。 */
    private const PROCESSING = 'usage:processing';

    /** 排入一筆待回報紀錄。idempotency_key 讓 dbap 去重(重送不重複計)。 */
    public function record(
        int $apiKeyId,
        int $subscriptionId,
        string $feature,
        int $units,
        string $status,           // success | failed
        ?string $externalRef = null,
        ?string $ip = null,       // 來源 IP(供 dbap multi_ip 偵測)
    ): void {
        Redis::connection()->rpush(self::PENDING, json_encode([
            'idempotency_key' => (string) Str::uuid(),
            'api_key_id' => $apiKeyId,
            'subscription_id' => $subscriptionId,
            'feature' => $feature,
            'units' => $units,
            'status' => $status,
            'external_ref' => $externalRef,
            'ip' => $ip,
            'occurred_at' => Carbon::now()->utc()->toIso8601ZuluString(),
        ], JSON_UNESCAPED_SLASHES));
    }

    /**
     * 批次 flush 到 dbap。回傳已送出的筆數。
     *
     * 可靠佇列:每筆先 `LMOVE pending → processing`(LEFT/RIGHT,保持 FIFO),dbap 確認收下
     * 才從 processing 移除;失敗或程序被殺,紀錄都還在 processing,下一輪開頭搬回 pending。
     * 單純 LPOP 的話,彈出後到 HTTP 成功之間被殺(部署重啟 / OOM)這批最多 500 筆就消失了——
     * usage_records 是計費的 source of truth,遺失 = 少收錢而且無跡可循(P1-2)。
     */
    public function flush(int $batchSize = 500): int
    {
        $redis = Redis::connection();
        $base = rtrim((string) config('services.internal.dbap_url'), '/');
        if ($base === '') {
            return 0;
        }

        // 上一輪中斷殘留的紀錄先回到待送佇列(重啟後自我修復,不需人工)。
        $this->recover($redis);

        $sent = 0;
        while (true) {
            $raws = [];
            for ($i = 0; $i < $batchSize; $i++) {
                $raw = $redis->lmove(self::PENDING, self::PROCESSING, 'LEFT', 'RIGHT');
                if (! is_string($raw)) {
                    break;
                }
                $raws[] = $raw;
            }
            if ($raws === []) {
                break;
            }

            $rows = [];
            foreach ($raws as $raw) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $rows[] = $decoded;
                }
            }

            // 整批都不是合法 JSON(理論上不會發生)→ 丟掉,不要讓它卡住整條佇列。
            if ($rows === []) {
                $this->done($redis, $raws);

                continue;
            }

            try {
                $res = Http::timeout(10)
                    ->withHeaders(['X-Internal-Token' => (string) config('services.internal.token')])
                    ->acceptJson()
                    ->post($base.'/internal/usage/batch', ['records' => $rows]);
            } catch (Throwable) {
                $res = null;
            }

            if ($res === null || ! $res->successful()) {
                $this->recover($redis);   // 搬回 pending,下次再試
                break;
            }

            $this->done($redis, $raws);
            $sent += count($rows);

            if (count($raws) < $batchSize) {
                break;
            }
        }

        return $sent;
    }

    /** processing 殘留 → 搬回 pending(從尾端取、推回頭端,原順序不變)。 */
    private function recover(Connection $redis): void
    {
        while (is_string($redis->lmove(self::PROCESSING, self::PENDING, 'RIGHT', 'LEFT'))) {
            // 搬到空為止
        }
    }

    /**
     * 確認送達 → 移除 processing 裡的這一批。
     * 逐筆 LREM(而不是 DEL 整個 list):萬一有另一個 flush 同時在跑,不會誤刪它正在送的紀錄。
     *
     * @param  list<string>  $raws
     */
    private function done(Connection $redis, array $raws): void
    {
        foreach ($raws as $raw) {
            // phpredis 原生參數順序是 (key, value, count);Laravel 的 lrem() 包裝用 Predis 的順序,
            // 與靜態分析看到的簽名對不上 → 走 command() 直接下原生順序。
            $redis->command('lrem', [self::PROCESSING, $raw, 1]);
        }
    }
}
