<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 向 dbap 查「本期已落地的成功用量」(CONTRACTS §2.2 period-total),給計數器重建用(B4)。
 *
 * Redis 的 `use:*` 計數是配額硬上限的依據;Redis 重啟 / 被清掉之後計數從 0 開始,
 * 客戶等於拿回整期配額。usage_records 才是計費的 source of truth,所以計數器新建時
 * 以它為底再往上加。
 */
class UsageTotalsClient
{
    /** @return int|null 本期成功用量;查不到(dbap 不可用)回 null,呼叫端就不補——寧可少擋,不要擋錯。 */
    public function periodTotal(int $subscriptionId, string $feature, string $periodStart): ?int
    {
        $base = rtrim((string) config('services.internal.dbap_url'), '/');
        if ($base === '' || $periodStart === '') {
            return null;
        }

        try {
            $res = Http::timeout(2)
                ->withHeaders(['X-Internal-Token' => (string) config('services.internal.token')])
                ->acceptJson()
                ->get($base.'/internal/usage/period-total', [
                    'subscription_id' => $subscriptionId,
                    'feature' => $feature,
                    'period_start' => $periodStart,
                ]);
        } catch (Throwable $e) {
            Log::warning('用量計數重建:查不到 dbap 本期用量', ['subscription_id' => $subscriptionId, 'feature' => $feature, 'error' => $e->getMessage()]);

            return null;
        }

        $units = $res->successful() ? $res->json('units') : null;
        if (! is_int($units)) {
            Log::warning('用量計數重建:dbap 回應非預期', ['subscription_id' => $subscriptionId, 'feature' => $feature, 'status' => $res->status()]);

            return null;
        }

        return $units;
    }
}
