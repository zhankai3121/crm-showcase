<?php

namespace Tests\Feature\Admin;

use App\Models\ApiKey;
use App\Models\Member;
use App\Models\Subscription;
use App\Services\EntitlementService;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 停權會員 → 手上的 API 金鑰當場失效(P0-1)。
 *
 * 後台確認框對管理員承諾「所有 API 金鑰會立刻停止服務」。若快照不含會員狀態,
 * 停權的會員照樣通過 api 的金鑰驗證:用量繼續累積、帳單繼續長大,而管理員以為已經斷了。
 * 金鑰有沒有真的斷,只有 Redis 快照說得準,所以斷言打在快照上。
 */
class MemberSuspendCutsApiAccessTest extends TestCase
{
    /** @var list<string> */
    private array $hashes = [];

    protected function tearDown(): void
    {
        // Redis 不在 RefreshDatabase 的交易裡,寫出去的快照要自己收。
        foreach ($this->hashes as $hash) {
            Redis::connection('shared')->del('ent:'.$hash);
        }

        parent::tearDown();
    }

    /** 會員 + 生效訂閱 + active 金鑰,快照已寫入 Redis。 */
    private function makeKey(string $memberStatus = 'active', string $subStatus = 'active'): ApiKey
    {
        $member = Member::factory()->create(['status' => $memberStatus]);
        $subscription = Subscription::factory()->create([
            'member_id' => $member->id,
            'status' => $subStatus,
        ]);
        $key = ApiKey::factory()->create([
            'member_id' => $member->id,
            'subscription_id' => $subscription->id,
        ]);
        $this->hashes[] = $key->key_hash;

        return $key;
    }

    /** @return array<string, mixed>|null */
    private function snapshot(ApiKey $key): ?array
    {
        $raw = Redis::connection('shared')->get('ent:'.$key->key_hash);
        if (! is_string($raw)) {
            return null;
        }
        $snapshot = json_decode($raw, true);

        return is_array($snapshot) ? $snapshot : null;
    }

    public function test_停權會員的金鑰快照被清掉(): void
    {
        $key = $this->makeKey();
        app(EntitlementService::class)->cache($key);
        $this->assertSame('active', $this->snapshot($key)['status'] ?? null);

        $this->actingAsAgent();
        $this->patchJson("/admin/members/{$key->member_id}/status", ['status' => 'suspended'])->assertOk();

        // 有效狀態非 live → 快照直接刪除,api 下一次呼叫 miss 後走 fallback 也一樣被擋。
        $this->assertNull($this->snapshot($key));
    }

    public function test_復權後快照回到_active(): void
    {
        $key = $this->makeKey(memberStatus: 'suspended');
        $this->actingAsAgent();

        $this->patchJson("/admin/members/{$key->member_id}/status", ['status' => 'active'])->assertOk();

        $this->assertSame('active', $this->snapshot($key)['status'] ?? null);
    }

    public function test_尚未轉為正式客戶的_lead_會員金鑰照常可用(): void
    {
        // lead 是 members.status 的 DB 預設值,後台新增客戶沒有狀態欄位 → 多數有訂閱的客戶停在 lead。
        // 把 lead 當停權會一上線就切斷所有人的金鑰;只有 suspended / churned 才擋。
        $key = $this->makeKey(memberStatus: 'lead');

        $snapshot = app(EntitlementService::class)->refreshByKeyHash($key->key_hash);

        $this->assertSame('active', $snapshot['status'] ?? null);
    }

    public function test_流失會員的金鑰快照狀態為_suspended(): void
    {
        $key = $this->makeKey(memberStatus: 'churned');

        $snapshot = app(EntitlementService::class)->refreshByKeyHash($key->key_hash);

        $this->assertSame('suspended', $snapshot['status'] ?? null);
    }

    public function test_停權會員走_fallback_時快照狀態為_suspended(): void
    {
        // 快照過期後 api 會打 dbap 的 fallback;那條路徑也必須反映會員狀態,
        // 否則停權只在「快照還在」的那 60 秒內有效。訂閱本身仍是 active。
        $key = $this->makeKey(memberStatus: 'suspended');

        $snapshot = app(EntitlementService::class)->refreshByKeyHash($key->key_hash);

        $this->assertSame('suspended', $snapshot['status'] ?? null);
        $this->assertSame('active', $key->subscription?->status);
    }
}
