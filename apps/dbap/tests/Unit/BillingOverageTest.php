<?php

namespace Tests\Unit;

use App\Models\Feature;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\PlanFeatureQuota;
use App\Models\Subscription;
use App\Models\UsageRecord;
use App\Services\BillingService;
use Tests\TestCase;

/**
 * 超量計費(CONTRACTS §6.2)。金額是 P0:算錯不會有人抱怨畫面壞掉,只會有人收到錯的帳單。
 * 每個案例的數字都設計成「手算可驗」(08-測試 C1.3)。
 */
class BillingOverageTest extends TestCase
{
    /** @param  array<string, mixed>  $quota */
    private function makeSubscription(array $quota = [], int $usedUnits = 0): Subscription
    {
        $plan = Plan::factory()->create(['price_monthly' => 1000]);
        $feature = Feature::factory()->create();
        PlanFeatureQuota::factory()->create([...[
            'plan_id' => $plan->id,
            'feature_id' => $feature->id,
            'included_quota' => 100,
            'overage_unit_price' => 2,
            'overage_block_size' => 1,
        ], ...$quota]);

        $sub = Subscription::factory()->ended()->create(['plan_id' => $plan->id]);

        if ($usedUnits > 0) {
            UsageRecord::factory()->create([
                'subscription_id' => $sub->id,
                'feature_id' => $feature->id,
                'units' => $usedUnits,
                'occurred_at' => $sub->current_period_start->copy()->addDay(),
            ]);
        }

        return $sub;
    }

    /**
     * 再掛一個功能(自帶配額與本期用量)到同一個方案上。
     * 多筆功能累加才看得出 float 的誤差,所以金額測試需要這個。
     *
     * @param  array<string, mixed>  $quota
     */
    private function addFeature(Subscription $sub, array $quota, int $usedUnits): void
    {
        $feature = Feature::factory()->create();
        PlanFeatureQuota::factory()->create([...[
            'plan_id' => $sub->plan_id,
            'feature_id' => $feature->id,
            'included_quota' => 100,
            'overage_block_size' => 1,
        ], ...$quota]);

        UsageRecord::factory()->create([
            'subscription_id' => $sub->id,
            'feature_id' => $feature->id,
            'units' => $usedUnits,
            'occurred_at' => $sub->current_period_start->copy()->addDay(),
        ]);
    }

    private function close(Subscription $sub): Invoice
    {
        $result = app(BillingService::class)->closePeriod($sub, force: true);
        $this->assertTrue($result['closed']);

        return $result['invoice'];
    }

    private function quotaFeatureId(Subscription $sub): int
    {
        $quota = $sub->plan?->planFeatureQuotas->first();
        $this->assertNotNull($quota);

        return $quota->feature_id;
    }

    public function test_內含額度內不收超量費(): void
    {
        $invoice = $this->close($this->makeSubscription(usedUnits: 100));

        $this->assertSame('0.00', $invoice->overage_amount);
        $this->assertSame('1000.00', $invoice->total_amount);
    }

    public function test_超出內含額度按單價計費(): void
    {
        // 用 150,內含 100 → 超量 50 單位 × 2 = 100
        $invoice = $this->close($this->makeSubscription(usedUnits: 150));

        $this->assertSame('100.00', $invoice->overage_amount);
        $this->assertSame('1100.00', $invoice->total_amount);
    }

    public function test_區塊計價無條件進位(): void
    {
        // 超量 50 單位、每 20 一個區塊 → ceil(50/20)=3 個區塊 × 5 = 15
        $invoice = $this->close($this->makeSubscription(
            quota: ['overage_block_size' => 20, 'overage_unit_price' => 5],
            usedUnits: 150,
        ));

        $this->assertSame('15.00', $invoice->overage_amount);
    }

    public function test_超量上限夾住計費單位(): void
    {
        // 超量 900,但 cap=10 → 只算 10 × 2 = 20(api 端已硬擋,這裡是第二道)
        $invoice = $this->close($this->makeSubscription(
            quota: ['overage_cap' => 10],
            usedUnits: 1000,
        ));

        $this->assertSame('20.00', $invoice->overage_amount);
    }

    public function test_失敗的呼叫不計費(): void
    {
        $sub = $this->makeSubscription(usedUnits: 150);
        // 再加 500 單位的失敗紀錄:留紀錄但不計費(鐵則5)
        UsageRecord::factory()->create([
            'subscription_id' => $sub->id,
            'feature_id' => $this->quotaFeatureId($sub),
            'units' => 500,
            'status' => 'failed',
            'occurred_at' => $sub->current_period_start->copy()->addDay(),
        ]);

        $this->assertSame('100.00', $this->close($sub)->overage_amount);
    }

    public function test_上期用量不算進本期(): void
    {
        $sub = $this->makeSubscription(usedUnits: 150);
        UsageRecord::factory()->create([
            'subscription_id' => $sub->id,
            'feature_id' => $this->quotaFeatureId($sub),
            'units' => 999,
            'occurred_at' => $sub->current_period_start->copy()->subDay(),   // 期間外
            'created_at' => now()->subMonths(3),                             // 上期帳單之前就寫進來了
        ]);
        // 上一期已經開過帳單,且開帳時間晚於那筆用量 → 它早就結算過,不該再算一次。
        Invoice::factory()->create([
            'subscription_id' => $sub->id,
            'period_start' => $sub->current_period_start->copy()->subMonth(),
            'period_end' => $sub->current_period_start->copy(),
            'created_at' => now()->subMonths(2),
        ]);

        $this->assertSame('100.00', $this->close($sub)->overage_amount);
    }

    public function test_關帳後才送達的遲到用量併入下一期(): void
    {
        // api 的回報可能在上一期關帳之後才寫進 dbap(dbap 停機、批次重送)。那些紀錄的
        // occurred_at 落在已關的期間,卻沒進過任何一張帳單 → 不撿回來就永遠不會被計費(P2-4)。
        $sub = $this->makeSubscription();
        Invoice::factory()->create([
            'subscription_id' => $sub->id,
            'period_start' => $sub->current_period_start->copy()->subMonth(),
            'period_end' => $sub->current_period_start->copy(),
            'created_at' => now()->subDays(2),
        ]);
        UsageRecord::factory()->create([
            'subscription_id' => $sub->id,
            'feature_id' => $this->quotaFeatureId($sub),
            'units' => 150,
            'occurred_at' => $sub->current_period_start->copy()->subDay(),   // 上期發生
            'created_at' => now()->subDay(),                                 // 但上期帳單開出後才送達
        ]);

        // 超量 50 單位 × 2 = 100
        $this->assertSame('100.00', $this->close($sub)->overage_amount);
    }

    public function test_小數單價逐項累加不失真(): void
    {
        // 單價 0.000001(DECIMAL(12,6))× 3 個區塊 = 0.000003,另一個功能 0.1 → 0.100003
        // → 落地成兩位小數 0.10。float 會讓這種「量級差很多的相加」悄悄偏掉。
        $sub = $this->makeSubscription(
            quota: ['overage_unit_price' => '0.000001', 'overage_block_size' => 20],
            usedUnits: 150,
        );
        $this->addFeature($sub, ['overage_unit_price' => '0.1'], usedUnits: 101);

        $invoice = $this->close($sub);

        $this->assertSame('0.10', $invoice->overage_amount);
        $this->assertSame('1000.10', $invoice->total_amount);
    }

    public function test_三筆零點一的超量合計精確為零點三(): void
    {
        // 0.1 + 0.1 + 0.1:float 會得到 0.30000000000000004,再與月費相加寫進
        // DECIMAL 欄位就只能靠 MySQL 四捨五入「剛好」對上 total = flat + overage 的 CHECK。
        $sub = $this->makeSubscription(quota: ['overage_unit_price' => '0.1'], usedUnits: 101);
        $this->addFeature($sub, ['overage_unit_price' => '0.1'], usedUnits: 101);
        $this->addFeature($sub, ['overage_unit_price' => '0.1'], usedUnits: 101);

        $invoice = $this->close($sub);

        $this->assertSame('0.30', $invoice->overage_amount);
        $this->assertSame('1000.30', $invoice->total_amount);
    }

    public function test_關帳冪等_同期不會開出第二張帳單(): void
    {
        $sub = $this->makeSubscription(usedUnits: 150);
        $first = $this->close($sub);

        // 同一期再關一次(把 period 撥回去模擬重複觸發)
        $sub->refresh()->update([
            'current_period_start' => $first->period_start,
            'current_period_end' => $first->period_end,
        ]);
        $second = app(BillingService::class)->closePeriod($sub->refresh(), force: true);

        $this->assertFalse($second['closed']);
        $this->assertSame('already_closed', $second['reason'] ?? null);
        $this->assertSame($first->id, $second['invoice']?->id);
    }

    public function test_關帳後週期往前推一個月(): void
    {
        $sub = $this->makeSubscription(usedUnits: 0);
        $oldEnd = $sub->current_period_end->copy();
        $this->close($sub);

        $sub->refresh();
        $this->assertTrue($sub->current_period_start->equalTo($oldEnd));
        $this->assertTrue($sub->current_period_end->equalTo($oldEnd->copy()->addMonth()));
    }

    public function test_未到期不關帳(): void
    {
        $plan = Plan::factory()->create();
        $sub = Subscription::factory()->create(['plan_id' => $plan->id]);   // 期末在未來

        $result = app(BillingService::class)->closePeriod($sub);

        $this->assertFalse($result['closed']);
        $this->assertSame('period_not_ended', $result['reason'] ?? null);
    }
}
