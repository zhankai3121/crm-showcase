<?php

namespace Tests\Feature\Member;

use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\Feature;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\PlanFeatureQuota;
use App\Models\Subscription;
use App\Models\UsageRecord;
use Tests\TestCase;

/** 會員自助(REQUIREMENTS #8)。全部以 $request->user() 為範圍,不接受任何外部 id。 */
class SelfServiceTest extends TestCase
{
    private Member $member;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        $plan = Plan::factory()->create(['price_monthly' => 1000]);
        $feature = Feature::factory()->create();
        PlanFeatureQuota::factory()->create([
            'plan_id' => $plan->id,
            'feature_id' => $feature->id,
            'included_quota' => 100,
        ]);

        $this->member = Member::factory()->create();
        $this->subscription = Subscription::factory()->create([
            'member_id' => $this->member->id,
            'plan_id' => $plan->id,
            'status' => 'active',
        ]);
        UsageRecord::factory()->create([
            'subscription_id' => $this->subscription->id,
            'feature_id' => $feature->id,
            'units' => 30,
            'occurred_at' => $this->subscription->current_period_start->copy()->addDay(),
        ]);

        $this->actingAs($this->member, 'member');
    }

    public function test_總覽回自己的訂閱與本期用量(): void
    {
        $response = $this->getJson('/member/overview')->assertOk();

        $response->assertJsonPath('member.id', $this->member->id)
            ->assertJsonPath('active_subscription.id', $this->subscription->id);
        $this->assertSame(30, $response->json('usage.0.used'));
        $this->assertSame(100, $response->json('usage.0.included_quota'));
    }

    public function test_訂閱不外洩金流欄位(): void
    {
        $content = $this->getJson('/member/subscriptions')->assertOk()->getContent() ?: '';

        // gateway / delinquent_at 是內部金流與催繳狀態,對會員無意義(BE-44)
        $this->assertStringNotContainsString('gateway', $content);
        $this->assertStringNotContainsString('delinquent_at', $content);
    }

    public function test_帳單只看得到自己的(): void
    {
        $mine = Invoice::factory()->create(['subscription_id' => $this->subscription->id]);
        $other = Invoice::factory()->create();   // 別人的訂閱

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->getJson('/member/invoices')->assertOk()->json('data');
        $ids = array_column($rows, 'id');

        $this->assertContains($mine->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public function test_金鑰只回安全欄位(): void
    {
        ApiKey::factory()->create([
            'member_id' => $this->member->id,
            'subscription_id' => $this->subscription->id,
        ]);

        $response = $this->getJson('/member/api-keys')->assertOk();

        $response->assertJsonStructure([['id', 'subscription_id', 'name', 'key_prefix', 'status']]);
        $this->assertStringNotContainsString('key_hash', $response->getContent() ?: '');
    }

    public function test_總覽帶本期預估超量費_與關帳同一公式(): void
    {
        // 內含 100、已用 30 → 還沒超量;把用量推到 150、單價 2 → 預估 100.00。
        PlanFeatureQuota::query()->update(['overage_unit_price' => 2, 'overage_block_size' => 1]);
        UsageRecord::factory()->create([
            'subscription_id' => $this->subscription->id,
            'feature_id' => PlanFeatureQuota::query()->value('feature_id'),
            'units' => 120,
            'occurred_at' => $this->subscription->current_period_start->copy()->addDays(2),
        ]);

        $this->getJson('/member/overview')
            ->assertOk()
            ->assertJsonPath('usage.0.used', 150)
            ->assertJsonPath('usage.0.overage_units', 50)
            ->assertJsonPath('usage.0.estimated_overage_amount', '100.00')
            ->assertJsonPath('usage.0.currency', 'TWD');
    }

    public function test_金流與訂閱沒有自助寫入路徑(): void
    {
        // 金流 / 權益寫入一律走管理端(鐵則1)。自助端唯一的寫入是「自己的金鑰」(存取憑證,不是權益)。
        $this->postJson('/member/subscriptions')->assertStatus(405);
        $this->postJson('/member/invoices')->assertStatus(405);
    }

    public function test_可以對自己的生效訂閱發行金鑰_只存雜湊(): void
    {
        $response = $this->postJson('/member/api-keys', ['subscription_id' => $this->subscription->id, 'name' => 'ci'])
            ->assertCreated()
            ->assertJsonStructure(['api_key' => ['id', 'key_prefix', 'status', 'expires_at'], 'plaintext']);

        $plain = (string) $response->json('plaintext');
        $key = ApiKey::query()->whereKey((int) $response->json('api_key.id'))->firstOrFail();
        $this->assertSame(hash('sha256', $plain), $key->key_hash);
        $this->assertStringNotContainsString('key_hash', $response->getContent() ?: '');
        $this->assertStringNotContainsString($plain, (string) json_encode(ApiKey::query()->get()->toArray()));
    }

    public function test_不能對別人的訂閱發行金鑰(): void
    {
        $other = Subscription::factory()->create(['status' => 'active']);

        $this->postJson('/member/api-keys', ['subscription_id' => $other->id, 'name' => 'steal'])->assertStatus(404);
        $this->assertSame(0, ApiKey::where('subscription_id', $other->id)->count());
    }

    public function test_每個訂閱的使用中金鑰有上限(): void
    {
        config(['services.member.max_active_keys_per_subscription' => 2]);
        ApiKey::factory()->count(2)->create(['member_id' => $this->member->id, 'subscription_id' => $this->subscription->id, 'status' => 'active']);
        // 已到期的不佔名額
        ApiKey::factory()->create(['member_id' => $this->member->id, 'subscription_id' => $this->subscription->id, 'status' => 'active', 'expires_at' => now()->subDay()]);

        $this->postJson('/member/api-keys', ['subscription_id' => $this->subscription->id, 'name' => 'third'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'API_KEY_LIMIT_REACHED');
    }

    public function test_非生效訂閱不能發行金鑰(): void
    {
        $this->subscription->update(['status' => 'canceled']);

        $this->postJson('/member/api-keys', ['subscription_id' => $this->subscription->id, 'name' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SUBSCRIPTION_NOT_LIVE');
    }

    public function test_可以撤銷自己的金鑰(): void
    {
        $key = ApiKey::factory()->create(['member_id' => $this->member->id, 'subscription_id' => $this->subscription->id, 'status' => 'active']);

        $this->deleteJson("/member/api-keys/{$key->id}")->assertOk();

        $this->assertSame('revoked', $key->refresh()->status);
    }

    public function test_撤銷別人的金鑰回_404_且對方金鑰不受影響(): void
    {
        $victim = ApiKey::factory()->create(['status' => 'active']);

        $this->deleteJson("/member/api-keys/{$victim->id}")->assertStatus(404);

        $this->assertSame('active', $victim->refresh()->status);
    }

    public function test_會員自助操作的稽核不會把會員_id_記成管理員(): void
    {
        // audit_logs.actor_id 外鍵指向 agents:會員的 id 不能被當成管理員寫進去。
        $this->postJson('/member/api-keys', ['subscription_id' => $this->subscription->id, 'name' => 'ci'])->assertCreated();

        $log = AuditLog::where('action', 'api_key.issue')->latest('id')->firstOrFail();
        $this->assertNull($log->actor_id);
        $this->assertSame('member', $log->meta['by'] ?? null);
    }
}
