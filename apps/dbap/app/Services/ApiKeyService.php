<?php

namespace App\Services;

use App\Models\ApiKey;
use App\Models\Subscription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * API 金鑰的生命週期:發行 / 輪換 / 撤銷(鐵則3 + D6)。管理端與會員自助端共用,
 * 規則只寫一份:只存 sha256、明文只回一次、任何變動立刻刷新 api 讀的權益快照。
 */
class ApiKeyService
{
    /** 會員自助 / 管理端發行的前綴。明文格式見 CONTRACTS §2.1。 */
    private const PREFIX = 'sk_live_';

    public function __construct(private readonly EntitlementService $entitlements) {}

    /**
     * 發行一把新金鑰並預熱快照。
     *
     * @param  'admin'|'member'  $by  誰發的(稽核與通知文案用)
     * @return array{key: ApiKey, plaintext: string}
     */
    public function issue(Subscription $subscription, string $name, ?Carbon $expiresAt = null, string $by = 'admin'): array
    {
        [$apiKey, $plain] = $this->create($subscription, $name, $expiresAt);
        $this->warm($apiKey);

        AuditLogger::record('api_key.issue', $apiKey, array_filter([
            'prefix' => $apiKey->key_prefix,
            'by' => $by,
            'expires_at' => $apiKey->expires_at?->toIso8601ZuluString(),
        ]));

        $member = $subscription->member;
        if ($member !== null) {
            ActivityLogger::record($member, 'note', ($by === 'member' ? '會員自助發行' : '發行')." API key {$apiKey->key_prefix}…");
            NotificationService::notifyMember($member, 'api_key.issued', 'API 金鑰已建立', array_values(array_filter([
                "您的訂閱新增了一把 API 金鑰({$apiKey->key_prefix}…)。",
                $apiKey->expires_at ? "到期時間:{$apiKey->expires_at->toDateTimeString()}(UTC)" : null,
                '基於安全,明文金鑰不會以 email 寄送。若這不是您或您的團隊建立的,請立即撤銷並聯絡我們。',
            ])), ['prefix' => $apiKey->key_prefix, 'by' => $by]);
        }

        return ['key' => $apiKey, 'plaintext' => $plain];
    }

    /**
     * 輪換:發一把新鑰(沿用舊鑰的 IP 白名單),舊鑰在寬限後到期。新舊並行一段時間,客戶有空檔換設定。
     * 寬限 0 = 舊鑰立刻失效(金鑰外洩時用)。舊鑰原本就更早到期的話,維持原本的到期日。
     *
     * @return array{key: ApiKey, plaintext: string, old: ApiKey}
     */
    public function rotate(ApiKey $old, int $graceHours, ?Carbon $newExpiresAt = null): array
    {
        $subscription = $old->subscription;
        if ($subscription === null) {
            throw new RuntimeException("api_key {$old->id} 沒有訂閱,無法輪換。");
        }

        $graceEnd = Carbon::now()->addHours($graceHours);
        $oldExpiresAt = $old->expires_at !== null && $old->expires_at->lt($graceEnd) ? $old->expires_at : $graceEnd;
        $name = Str::limit($old->name, 200, '').' (rotated '.Carbon::now()->toDateString().')';

        [$new, $plain] = DB::transaction(function () use ($old, $subscription, $name, $newExpiresAt, $oldExpiresAt) {
            [$new, $plain] = $this->create($subscription, $name, $newExpiresAt);

            // 白名單是這把金鑰的安全設定:輪換時悄悄丟掉 = 換完鑰匙門就沒鎖了。
            foreach ($old->whitelistEntries as $entry) {
                $new->whitelistEntries()->create(['ip_cidr' => $entry->ip_cidr]);
            }
            $old->update(['expires_at' => $oldExpiresAt]);

            return [$new, $plain];
        });

        $this->warm($new);
        $this->warm($old);

        AuditLogger::record('api_key.rotate', $old, [
            'new_key_id' => $new->id,
            'new_prefix' => $new->key_prefix,
            'grace_hours' => $graceHours,
            'old_expires_at' => $oldExpiresAt->toIso8601ZuluString(),
        ]);

        $member = $subscription->member;
        if ($member !== null) {
            ActivityLogger::record($member, 'note', "輪換 API key {$old->key_prefix}… → {$new->key_prefix}…");
            NotificationService::notifyMember($member, 'api_key.rotated', 'API 金鑰已輪換', [
                "已為您發行新的 API 金鑰({$new->key_prefix}…),請盡快更新您的整合設定。",
                "舊金鑰({$old->key_prefix}…)將於 {$oldExpiresAt->toDateTimeString()}(UTC)失效。",
            ], ['old_prefix' => $old->key_prefix, 'new_prefix' => $new->key_prefix]);
        }

        return ['key' => $new, 'plaintext' => $plain, 'old' => $old];
    }

    /**
     * 撤銷:狀態改 revoked + 立刻清快照(api 下一個請求就擋)。重複撤銷是 no-op。
     *
     * @param  'admin'|'member'  $by
     */
    public function revoke(ApiKey $apiKey, string $by = 'admin'): void
    {
        if ($apiKey->status !== 'revoked') {
            $apiKey->update(['status' => 'revoked']);
        }
        $this->entitlements->forget($apiKey->key_hash);

        AuditLogger::record('api_key.revoke', $apiKey, ['prefix' => $apiKey->key_prefix, 'by' => $by]);
        $member = $apiKey->member;
        if ($member !== null) {
            ActivityLogger::record($member, 'note', ($by === 'member' ? '會員自助撤銷' : '撤銷')." API key {$apiKey->key_prefix}…");
        }
    }

    /** @return array{0: ApiKey, 1: string} */
    private function create(Subscription $subscription, string $name, ?Carbon $expiresAt): array
    {
        $plain = self::PREFIX.Str::random(32);

        $apiKey = ApiKey::create([
            'member_id' => $subscription->member_id,
            'subscription_id' => $subscription->id,
            'name' => $name,
            'key_prefix' => substr($plain, 0, 12),
            'key_hash' => hash('sha256', $plain),   // 與 api 端一致(CONTRACTS §2.1)
            'status' => 'active',
            'expires_at' => $expiresAt,
        ]);

        return [$apiKey, $plain];
    }

    /** 重建並寫入快照(api 立即看到最新狀態)。 */
    private function warm(ApiKey $apiKey): void
    {
        $apiKey->load(['member:id,status', 'subscription.plan.planFeatureQuotas.feature', 'whitelistEntries']);
        $this->entitlements->cache($apiKey);
    }
}
