<?php

namespace Tests\Feature\Billing;

use App\Models\Feature;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\PlanFeatureQuota;
use App\Models\Subscription;
use App\Models\UsageRecord;
use App\Services\BillingService;
use Tests\TestCase;

/**
 * 試用到期自動轉正式(CONTRACTS §6.5)。
 *
 * 以前 closeDue 只撈 active / past_due,試用中的訂閱永遠不會結束 = 免費永久使用。
 * 轉正不開試用期帳單,而且試用期的用量永遠不計費——包括「轉正之後才送達」的遲到回報。
 */
class TrialConversionTest extends TestCase
{
    private function trialEnded(): Subscription
    {
        return Subscription::factory()->ended()->create(['status' => 'trialing']);
    }

    public function test_到期的試用轉為正式且不開帳(): void
    {
        $subscription = $this->trialEnded();
        $trialEnd = $subscription->current_period_end->copy();

        $invoices = app(BillingService::class)->closeDue();

        $subscription->refresh();
        $this->assertSame(0, $invoices);
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->trial_ended_at?->equalTo($trialEnd));
        $this->assertTrue($subscription->current_period_start->equalTo($trialEnd));
        $this->assertSame(0, Invoice::where('subscription_id', $subscription->id)->count());
    }

    public function test_重跑排程不會重複轉正(): void
    {
        $subscription = $this->trialEnded();
        app(BillingService::class)->closeDue();
        $periodStart = $subscription->refresh()->current_period_start->copy();

        app(BillingService::class)->closeDue();

        $this->assertTrue($subscription->refresh()->current_period_start->equalTo($periodStart));
        $this->assertSame(0, Invoice::where('subscription_id', $subscription->id)->count());
    }

    public function test_未到期的試用不轉正(): void
    {
        $subscription = Subscription::factory()->create(['status' => 'trialing']);

        $result = app(BillingService::class)->closePeriod($subscription);

        $this->assertFalse($result['closed']);
        $this->assertSame('trialing', $subscription->refresh()->status);
    }

    public function test_試用期用量在第一張正式帳單不計費_含遲到回報(): void
    {
        $plan = Plan::factory()->create(['price_monthly' => 1000]);
        $feature = Feature::factory()->create();
        PlanFeatureQuota::factory()->create([
            'plan_id' => $plan->id,
            'feature_id' => $feature->id,
            'included_quota' => 100,
            'overage_unit_price' => 2,
            'overage_block_size' => 1,
        ]);
        $subscription = Subscription::factory()->ended()->create(['status' => 'trialing', 'plan_id' => $plan->id]);
        $trialUsageAt = $subscription->current_period_start->copy()->addDay();

        app(BillingService::class)->closePeriod($subscription);
        $subscription->refresh();

        // 試用期間發生、但轉正之後才送達 dbap 的用量:以前會被當成「遲到用量」算進第一張帳單。
        UsageRecord::factory()->create([
            'subscription_id' => $subscription->id,
            'feature_id' => $feature->id,
            'units' => 5000,
            'occurred_at' => $trialUsageAt,
        ]);
        // 正式期間的用量:超量 50 × 2 = 100。
        UsageRecord::factory()->create([
            'subscription_id' => $subscription->id,
            'feature_id' => $feature->id,
            'units' => 150,
            'occurred_at' => $subscription->current_period_start->copy()->addDay(),
        ]);

        $invoice = app(BillingService::class)->closePeriod($subscription, force: true)['invoice'];

        $this->assertNotNull($invoice);
        $this->assertSame('100.00', $invoice->overage_amount);
        $this->assertSame('1100.00', $invoice->total_amount);
    }

    public function test_管理員可以強制提前轉正(): void
    {
        $this->actingAsAgent();
        $subscription = Subscription::factory()->create(['status' => 'trialing']);

        $this->postJson("/admin/subscriptions/{$subscription->id}/close-period", ['force' => true])
            ->assertOk()
            ->assertJson(['closed' => true, 'converted' => true, 'invoice' => null]);

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertNotNull($subscription->trial_ended_at);
        $this->assertTrue($subscription->current_period_end->isFuture());
    }
}
