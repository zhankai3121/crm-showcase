<?php

namespace App\Services;

use App\Models\ApiKey;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * 權益快照(entitlement snapshot)服務。CONTRACTS §2.1。
 *
 * 熱路徑由 api 直接讀 Redis `ent:{key_hash}`(規則,不含即時用量)。
 * dbap 是唯一寫入者:
 *   - fallback 端點(api 快取 miss)順手回寫(見 Http\Controllers\Internal\EntitlementController)。
 *   - 訂閱 / 方案 / 權益變動時主動回寫(admin 端點建立後呼叫 self::cache());變動即失效用 self::forget()。
 *
 * Redis 走 `shared` 連線(prefix 空字串 → key 字面值),api 端讀同一份。見 CONTRACTS §3。
 */
class EntitlementService
{
    /** 快照 TTL(秒)。CONTRACTS §2.1 / §3:60s 起跳。 */
    public const TTL = 60;

    /**
     * TTL 抖動上限(秒)。同一批金鑰(例如方案變更一次刷新全部)若 TTL 完全一樣,
     * 會在同一秒一起過期、一起打 dbap fallback;加 0–15 秒亂數把到期時間攤開(B3)。
     */
    public const TTL_JITTER = 15;

    private const KEY_PREFIX = 'ent:';

    /**
     * 依 key_hash 找 active 金鑰、建快照、回寫 Redis 並回傳。
     * 找不到 / 已撤銷 → 清掉殘留快照並回 null(端點轉 404)。
     *
     * @return array<string, mixed>|null
     */
    public function refreshByKeyHash(string $keyHash): ?array
    {
        $apiKey = ApiKey::query()
            ->where('key_hash', $keyHash)
            ->where('status', 'active')
            ->with([
                'member:id,status',
                'subscription.plan.planFeatureQuotas.feature',
                'whitelistEntries',
            ])
            ->first();

        if ($apiKey === null || $apiKey->subscription === null) {
            $this->forget($keyHash);

            return null;
        }

        return $this->cache($apiKey);
    }

    /**
     * 建快照 + 寫 Redis(TTL 60–75s),回傳快照陣列。
     * 供 admin 端在訂閱/方案/權益變動後主動刷新。
     *
     * @return array<string, mixed>
     */
    public function cache(ApiKey $apiKey): array
    {
        $snapshot = $this->buildSnapshot($apiKey);

        $this->shared()->setex(
            self::KEY_PREFIX.$apiKey->key_hash,
            self::TTL + random_int(0, self::TTL_JITTER),
            json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );

        return $snapshot;
    }

    /** 失效:刪除快照(撤銷金鑰 / 取消訂閱時呼叫)。 */
    public function forget(string $keyHash): void
    {
        $this->shared()->del(self::KEY_PREFIX.$keyHash);
    }

    /**
     * 訂閱變動(狀態 / 期間 / 換方案)→ 刷新該訂閱所有 active 金鑰的快照。
     * 訂閱非生效(取消 / 停權)或會員本身非 active → 直接刪掉快照,api 端即擋下。
     */
    public function refreshSubscription(Subscription $subscription): void
    {
        $keys = $subscription->apiKeys()
            ->where('status', 'active')
            ->with(['member:id,status', 'subscription.plan.planFeatureQuotas.feature', 'whitelistEntries'])
            ->get();

        foreach ($keys as $key) {
            // 有效狀態(含會員本身是否 active)決定留或刪,與快照內的 status 用同一條規則。
            in_array($this->effectiveStatus($key, $subscription->status), Subscription::LIVE_STATUSES, true)
                ? $this->cache($key)
                : $this->forget($key->key_hash);
        }
    }

    /**
     * 會員狀態變動(停權 / 流失 / 復權)→ 刷新該會員所有訂閱的金鑰快照。
     * 不刷的話,被停權的會員手上的金鑰會一直有效到快照過期之後重新 fallback 為止,
     * 用量與計費繼續累積(P0-1)。
     */
    public function refreshMember(Member $member): void
    {
        foreach ($member->subscriptions as $subscription) {
            $this->refreshSubscription($subscription);
        }
    }

    /** 方案 / 配額變動 → 刷新掛在該方案上、所有 active 訂閱的 active 金鑰快照。 */
    public function refreshPlan(Plan $plan): void
    {
        ApiKey::query()
            ->where('status', 'active')
            ->whereHas('subscription', fn ($q) => $q->where('plan_id', $plan->id))
            ->with(['member:id,status', 'subscription.plan.planFeatureQuotas.feature', 'whitelistEntries'])
            ->chunkById(200, function ($keys): void {
                foreach ($keys as $key) {
                    $this->cache($key);
                }
            });
    }

    /**
     * 組 CONTRACTS §2.1 的快照 JSON。
     * 只放「規則」(allowed / unit / rate_limit / included_quota / overage_allowed),不放即時用量。
     *
     * @return array<string, mixed>
     */
    public function buildSnapshot(ApiKey $apiKey): array
    {
        $subscription = $apiKey->subscription;
        $plan = $subscription?->plan;
        if ($subscription === null || $plan === null) {
            // 外鍵保證金鑰掛在訂閱上、訂閱掛在方案上;真的走到這裡代表資料壞了。
            // 寧可大聲失敗,也不要寫出一份殘缺的快照——api 會照著它放行。
            throw new RuntimeException("api_key {$apiKey->id} 缺少訂閱或方案,無法建立權益快照。");
        }

        $features = [];
        foreach ($plan->planFeatureQuotas as $quota) {
            $feature = $quota->feature;
            if ($feature === null || $feature->status === 'disabled') {
                continue;
            }

            // 「此列存在」= 此方案允許此功能。overage_unit_price 為 null = 硬上限(不允許超量)。
            // overage_cap:允許超量時,included 之上還能再超量的單位數(null = 無上限)。api 據此硬擋(#5)。
            $features[$feature->code] = [
                'allowed' => true,
                'unit' => $feature->unit,
                'rate_limit_per_min' => $quota->rate_limit_per_min,
                'included_quota' => $quota->included_quota,
                'overage_allowed' => $quota->overage_unit_price !== null,
                'overage_cap' => $quota->overage_cap,
            ];
        }

        return [
            'api_key_id' => $apiKey->id,
            'member_id' => $apiKey->member_id,
            'subscription_id' => $subscription->id,
            'status' => $this->effectiveStatus($apiKey, $subscription->status),
            'period' => [
                'start' => $subscription->current_period_start->utc()->toIso8601ZuluString(),
                'end' => $subscription->current_period_end->utc()->toIso8601ZuluString(),
            ],
            'features' => (object) $features,
            'ip_whitelist' => $apiKey->whitelistEntries->pluck('ip_cidr')->all(),
            // 過期的金鑰照樣有快照:api 依此回 401 api_key_expired(比「金鑰無效」清楚),
            // 快照也順便當負快取,過期金鑰不會每次都打 dbap fallback。
            'expires_at' => $apiKey->expires_at?->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * 快照對外的「有效狀態」:會員被停權 / 流失(Member::API_BLOCKED_STATUSES)時,
     * 不管訂閱掛在哪個狀態,一律回 suspended——訂閱狀態本身仍原樣存在 DB,
     * 只是對 api 而言這把金鑰不該再放行(P0-1)。
     * `lead`(DB 預設值)與 `active` 都放行;沒有會員(資料壞了)則一律擋。
     */
    private function effectiveStatus(ApiKey $apiKey, string $subscriptionStatus): string
    {
        $member = $apiKey->member;

        return $member === null || $member->blocksApiAccess() ? 'suspended' : $subscriptionStatus;
    }

    /** 跨 app 共用的 Redis 連線(prefix 空 → key 字面值)。CONTRACTS §3。 */
    private function shared(): Connection
    {
        return Redis::connection('shared');
    }
}
