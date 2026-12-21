<?php

namespace Tests\Feature\Internal;

use App\Models\Feature;
use App\Models\Subscription;
use App\Models\UsageRecord;
use Tests\TestCase;

/**
 * GET /internal/usage/period-total(CONTRACTS §2.2):api 的 Redis 計數器新建時拿來當底數(B4)。
 * 數字錯了,配額硬上限就跟著錯——多算會誤擋客戶,少算會放行超賣。
 */
class UsagePeriodTotalTest extends TestCase
{
    private const TOKEN = 'test-internal-token';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.token' => self::TOKEN]);
    }

    public function test_只算本期成功用量(): void
    {
        $subscription = Subscription::factory()->create();
        $feature = Feature::factory()->create(['code' => 'echo_total_test']);
        $other = Feature::factory()->create();
        $periodStart = now()->subDays(10)->startOfDay();

        $record = fn (array $attrs) => UsageRecord::factory()->create([
            'subscription_id' => $subscription->id,
            'feature_id' => $feature->id,
            'status' => 'success',
            'occurred_at' => $periodStart->copy()->addDay(),
            ...$attrs,
        ]);
        $record(['units' => 30]);
        $record(['units' => 12]);
        $record(['units' => 500, 'status' => 'failed']);                               // 失敗不佔配額
        $record(['units' => 700, 'occurred_at' => $periodStart->copy()->subSecond()]); // 上一期
        $record(['units' => 900, 'feature_id' => $other->id]);                         // 別的功能

        $this->getJson('/internal/usage/period-total?'.http_build_query([
            'subscription_id' => $subscription->id,
            'feature' => 'echo_total_test',
            'period_start' => $periodStart->toIso8601ZuluString(),
        ]), ['X-Internal-Token' => self::TOKEN])
            ->assertOk()
            ->assertExactJson(['units' => 42]);
    }

    public function test_未知功能回零(): void
    {
        $this->getJson('/internal/usage/period-total?subscription_id=1&feature=nope&period_start=2026-09-01T00:00:00Z', ['X-Internal-Token' => self::TOKEN])
            ->assertOk()
            ->assertExactJson(['units' => 0]);
    }

    public function test_沒帶內部權杖回_401(): void
    {
        $this->getJson('/internal/usage/period-total?subscription_id=1&feature=echo&period_start=2026-09-01')
            ->assertStatus(401);
    }
}
