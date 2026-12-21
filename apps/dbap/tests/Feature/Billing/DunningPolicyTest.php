<?php

namespace Tests\Feature\Billing;

use App\Models\Invoice;
use App\Models\Subscription;
use App\Services\BillingService;
use Tests\TestCase;

/**
 * 催繳政策(CONTRACTS §6.4):只有「已開立」的帳單算欠費,寬限從 issued_at 起算。
 *
 * 舊規則把 draft 也算未付、寬限預設 0 → 每月關帳當下全體客戶被停權,
 * 而客戶根本還沒收到帳單。這組測試把新規則的四個狀態釘住。
 */
class DunningPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 容器的 env_file 可能帶著開發用的寬限值;測試明確指定,不吃環境。
        config(['services.billing.dunning_grace_days' => 7]);
    }

    private function subscriptionWithInvoice(string $invoiceStatus, ?string $issuedAt): Subscription
    {
        $subscription = Subscription::factory()->create(['status' => 'active']);
        Invoice::factory()->create([
            'subscription_id' => $subscription->id,
            'status' => $invoiceStatus,
            'issued_at' => $issuedAt,
        ]);

        return $subscription;
    }

    private function evaluate(Subscription $subscription): Subscription
    {
        app(BillingService::class)->evaluateDunning($subscription);

        return $subscription->refresh();
    }

    public function test_只有草稿帳單不算欠費(): void
    {
        $subscription = $this->evaluate($this->subscriptionWithInvoice('draft', null));

        $this->assertSame('active', $subscription->status);
        $this->assertNull($subscription->delinquent_at);
    }

    public function test_已開立且在寬限內轉為_past_due(): void
    {
        $subscription = $this->evaluate($this->subscriptionWithInvoice('issued', now()->subDays(2)->toDateTimeString()));

        $this->assertSame('past_due', $subscription->status);
        $this->assertNotNull($subscription->delinquent_at);
    }

    public function test_已開立且逾寬限自動停權(): void
    {
        $subscription = $this->evaluate($this->subscriptionWithInvoice('issued', now()->subDays(8)->toDateTimeString()));

        $this->assertSame('suspended', $subscription->status);
        $this->assertNotNull($subscription->delinquent_at);
    }

    public function test_寬限從開立時間起算而非期末(): void
    {
        // 期末早就過了(帳單是上個月的),但昨天才開給客戶 → 仍在寬限內。
        $subscription = Subscription::factory()->create(['status' => 'active']);
        Invoice::factory()->create([
            'subscription_id' => $subscription->id,
            'status' => 'issued',
            'period_start' => now()->subMonths(3),
            'period_end' => now()->subMonths(2),
            'issued_at' => now()->subDay(),
        ]);

        $this->assertSame('past_due', $this->evaluate($subscription)->status);
    }

    public function test_付清後自動復權(): void
    {
        $subscription = $this->subscriptionWithInvoice('issued', now()->subDays(8)->toDateTimeString());
        $this->evaluate($subscription);
        $this->assertSame('suspended', $subscription->status);

        Invoice::where('subscription_id', $subscription->id)->update(['status' => 'paid']);
        $subscription = $this->evaluate($subscription);

        $this->assertSame('active', $subscription->status);
        $this->assertNull($subscription->delinquent_at);
    }

    public function test_關帳產生草稿不會停權(): void
    {
        $subscription = Subscription::factory()->ended()->create(['status' => 'active']);

        $result = app(BillingService::class)->closePeriod($subscription);

        $this->assertTrue($result['closed']);
        $this->assertSame('draft', $result['invoice']?->status);
        $this->assertSame('active', $subscription->refresh()->status);
    }

    public function test_每日掃描只撈已開立的帳單(): void
    {
        $draftOnly = $this->subscriptionWithInvoice('draft', null);
        $overdue = $this->subscriptionWithInvoice('issued', now()->subDays(30)->toDateTimeString());

        $this->assertSame(1, app(BillingService::class)->runDunning());

        $this->assertSame('active', $draftOnly->refresh()->status);
        $this->assertSame('suspended', $overdue->refresh()->status);
    }
}
