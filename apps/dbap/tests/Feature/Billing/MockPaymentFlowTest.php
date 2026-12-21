<?php

namespace Tests\Feature\Billing;

use App\Models\Feature;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\PaymentTransaction;
use App\Models\PaymentWebhookEvent;
use App\Models\Plan;
use App\Models\PlanFeatureQuota;
use App\Models\Subscription;
use App\Models\UsageRecord;
use App\Services\BillingService;
use App\Services\Payment\MockPaymentGateway;
use Tests\TestCase;

/**
 * 假金流完整訂閱流程測試:
 *   1. 開關關閉時全面 404
 *   2. 會員自助選方案 → 簽章結帳 → 假收銀台刷卡成功 → 開通訂閱 + 首期帳單 + 假電子發票 + 重複 Webhook 冪等
 *   3. 刷卡失敗不開通訂閱
 *   4. 會員 IDOR 防護(不能碰別人的交易單 / 帳單 / 訂閱)
 *   5. 欠費停權後線上補繳帳單 → 自動復權 + 假電子發票
 *   6. 獨立 /webhooks/payment/mock 端點驗簽與防竄改
 *   7. 後台金流模擬器(續扣含超量 / 扣款失敗 / 逾期停權 / 重放冪等 / 竄改簽章)
 */
class MockPaymentFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payment.mock.enabled' => true,
            'payment.mock.secret' => 'test-mock-payment-secret',
            'payment.mock.einvoice_auto_issue' => true,
            'services.billing.dunning_grace_days' => 7,
        ]);
    }

    private function actingAsMember(?Member $member = null): Member
    {
        $member ??= Member::factory()->create([
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $this->actingAs($member, 'member');

        return $member;
    }

    public function test_假金流關閉時所有模擬端點與_webhook_回_404(): void
    {
        config(['payment.mock.enabled' => false]);
        $member = $this->actingAsMember();
        $plan = Plan::factory()->create(['status' => 'active']);

        $this->getJson('/member/plans')
            ->assertOk()
            ->assertJson(['mock_payment_enabled' => false]);

        $this->postJson('/member/checkout/subscribe', ['plan_id' => $plan->id])->assertNotFound();
        $this->postJson('/webhooks/payment/mock', ['EventID' => 'evt_1'])->assertNotFound();

        $this->actingAsAgent();
        $sub = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
        $this->getJson('/admin/mock-payment/status')->assertOk()->assertJson(['enabled' => false]);
        $this->postJson("/admin/subscriptions/{$sub->id}/mock-payment/simulate", ['scenario' => 'renew_success'])
            ->assertNotFound();
    }

    public function test_會員自助訂閱結帳成功_開通訂閱與假發票並驗證冪等(): void
    {
        $member = $this->actingAsMember();
        $plan = Plan::factory()->create(['price_monthly' => 990, 'currency' => 'TWD', 'status' => 'active']);

        $created = $this->postJson('/member/checkout/subscribe', ['plan_id' => $plan->id])
            ->assertCreated()
            ->json();

        $tradeNo = (string) $created['transaction']['merchant_trade_no'];
        $checkoutFields = $created['checkout']['fields'];

        $this->getJson("/member/mock-gateway/transactions/{$tradeNo}")
            ->assertOk()
            ->assertJsonPath('transaction.status', 'pending');

        $submitted = $this->postJson("/member/mock-gateway/transactions/{$tradeNo}/submit", [
            'scenario' => 'success',
            'simulate_duplicate_webhook' => true,
            'checkout_fields' => $checkoutFields,
        ])
            ->assertOk()
            ->assertJsonPath('transaction.status', 'paid')
            ->assertJsonPath('webhook_result.status', 'processed')
            ->assertJsonPath('duplicate_replay_result.status', 'duplicate')
            ->json();

        $einvoice = (string) $submitted['webhook_result']['einvoice_number'];
        $this->assertMatchesRegularExpression('/^MK\d{8}$/', $einvoice);

        $sub = Subscription::where('member_id', $member->id)->first();
        $this->assertNotNull($sub);
        $this->assertSame('active', $sub->status);
        $this->assertSame('mock', $sub->gateway);
        $this->assertNotNull($sub->gateway_subscription_ref);

        // 重送同一筆 Webhook 後仍只有一張帳單、一筆事件紀錄。
        $this->assertSame(1, Invoice::where('subscription_id', $sub->id)->count());
        $this->assertSame(1, PaymentWebhookEvent::count());
        $invoice = Invoice::where('subscription_id', $sub->id)->firstOrFail();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame('990.00', $invoice->total_amount);
        $this->assertSame($einvoice, $invoice->einvoice_number);
    }

    public function test_刷卡失敗不開通訂閱(): void
    {
        $member = $this->actingAsMember();
        $plan = Plan::factory()->create(['price_monthly' => 500, 'status' => 'active']);

        $tradeNo = (string) $this->postJson('/member/checkout/subscribe', ['plan_id' => $plan->id])
            ->assertCreated()
            ->json('transaction.merchant_trade_no');

        $this->postJson("/member/mock-gateway/transactions/{$tradeNo}/submit", [
            'scenario' => 'declined',
        ])
            ->assertOk()
            ->assertJsonPath('transaction.status', 'failed');

        $this->assertSame(0, Subscription::where('member_id', $member->id)->count());
    }

    public function test_會員不能存取別人的結帳單或帳單_防_idor(): void
    {
        $alice = Member::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $bob = Member::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $plan = Plan::factory()->create(['status' => 'active']);

        $this->actingAsMember($alice);
        $tradeNo = (string) $this->postJson('/member/checkout/subscribe', ['plan_id' => $plan->id])
            ->assertCreated()
            ->json('transaction.merchant_trade_no');

        $aliceSub = Subscription::factory()->create(['member_id' => $alice->id, 'plan_id' => $plan->id]);
        $aliceInvoice = Invoice::factory()->create([
            'subscription_id' => $aliceSub->id,
            'status' => 'issued',
            'issued_at' => now(),
        ]);

        // 切換為 Bob:所有屬於 Alice 的資源一律 404。
        $this->actingAsMember($bob);
        $this->getJson("/member/mock-gateway/transactions/{$tradeNo}")->assertNotFound();
        $this->postJson("/member/mock-gateway/transactions/{$tradeNo}/submit", ['scenario' => 'success'])->assertNotFound();
        $this->postJson("/member/invoices/{$aliceInvoice->id}/checkout")->assertNotFound();
        $this->postJson("/member/subscriptions/{$aliceSub->id}/cancel")->assertNotFound();
    }

    public function test_欠費停權的會員線上補繳帳單後自動復權並開假發票(): void
    {
        $member = $this->actingAsMember();
        $sub = Subscription::factory()->create(['member_id' => $member->id, 'status' => 'active', 'gateway' => 'mock']);
        $invoice = Invoice::factory()->create([
            'subscription_id' => $sub->id,
            'status' => 'issued',
            'flat_amount' => 1000,
            'overage_amount' => 200,
            'total_amount' => 1200,
            'issued_at' => now()->subDays(10),
        ]);

        // 先跑催繳 → 逾寬限停權。
        app(BillingService::class)->evaluateDunning($sub);
        $this->assertSame('suspended', $sub->refresh()->status);
        $this->assertNotNull($sub->delinquent_at);

        // 會員建立補繳結帳單並於假收銀台刷卡成功。
        $tradeNo = (string) $this->postJson("/member/invoices/{$invoice->id}/checkout")
            ->assertCreated()
            ->json('transaction.merchant_trade_no');

        $this->postJson("/member/mock-gateway/transactions/{$tradeNo}/submit", ['scenario' => 'success'])
            ->assertOk()
            ->assertJsonPath('transaction.status', 'paid');

        $invoice->refresh();
        $sub->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertMatchesRegularExpression('/^MK\d{8}$/', (string) $invoice->einvoice_number);
        $this->assertSame('active', $sub->status);
        $this->assertNull($sub->delinquent_at);
    }

    public function test_獨立_webhook_端點驗簽與重送冪等(): void
    {
        $member = Member::factory()->create(['status' => 'active']);
        $sub = Subscription::factory()->create(['member_id' => $member->id, 'gateway' => 'mock']);
        $invoice = Invoice::factory()->create([
            'subscription_id' => $sub->id,
            'status' => 'issued',
            'flat_amount' => 800,
            'overage_amount' => 0,
            'total_amount' => 800,
            'issued_at' => now(),
        ]);
        $tx = PaymentTransaction::create([
            'merchant_trade_no' => 'TXN_WEBHOOK_TEST_1',
            'gateway' => 'mock',
            'type' => 'invoice_pay',
            'status' => 'pending',
            'member_id' => $member->id,
            'plan_id' => $sub->plan_id,
            'subscription_id' => $sub->id,
            'invoice_id' => $invoice->id,
            'amount' => '800.00',
            'currency' => $invoice->currency,
        ]);

        $payload = app(MockPaymentGateway::class)->buildSignedWebhookPayload($tx, 'checkout.paid', true);

        // 1) 簽章錯誤 → 400
        $this->postJson('/webhooks/payment/mock', [...$payload, 'CheckMacValue' => 'INVALID'])
            ->assertStatus(400);
        $this->assertSame('issued', $invoice->refresh()->status);

        // 2) 合法簽章 → 200 processed
        $this->postJson('/webhooks/payment/mock', $payload)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'processed']);
        $this->assertSame('paid', $invoice->refresh()->status);

        // 3) 原封重送同一 EventID → 200 duplicate(冪等)
        $this->postJson('/webhooks/payment/mock', $payload)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'duplicate']);
        $this->assertSame(1, PaymentWebhookEvent::count());
    }

    public function test_後台模擬器完整跑通續扣含超量_失敗催繳_逾期停權與重放防偽(): void
    {
        $this->actingAsAgent();

        $plan = Plan::factory()->create(['price_monthly' => 1000, 'currency' => 'TWD']);
        $feature = Feature::factory()->create();
        PlanFeatureQuota::factory()->create([
            'plan_id' => $plan->id,
            'feature_id' => $feature->id,
            'included_quota' => 100,
            'overage_unit_price' => 3,
            'overage_block_size' => 1,
        ]);

        $sub = Subscription::factory()->create([
            'plan_id' => $plan->id,
            'status' => 'active',
            'gateway' => 'mock',
            'gateway_subscription_ref' => 'MOCKSUB_ADMIN_1',
        ]);
        // 本期使用 120 單位 → 超量 20 × 3 = 60 → 帳單應為 1060.00。
        UsageRecord::factory()->create([
            'subscription_id' => $sub->id,
            'feature_id' => $feature->id,
            'units' => 120,
            'occurred_at' => $sub->current_period_start->copy()->addDay(),
        ]);

        // 1) 模擬續扣成功(含超量 + 假發票)
        $this->postJson("/admin/subscriptions/{$sub->id}/mock-payment/simulate", ['scenario' => 'renew_success'])
            ->assertOk()
            ->assertJsonPath('invoice.status', 'paid')
            ->assertJsonPath('invoice.overage_amount', '60.00')
            ->assertJsonPath('invoice.total_amount', '1060.00');

        // 2) 重放上次 Webhook → duplicate
        $this->postJson("/admin/subscriptions/{$sub->id}/mock-payment/simulate", ['scenario' => 'replay_last_webhook'])
            ->assertOk()
            ->assertJsonPath('webhook_result.status', 'duplicate');

        // 3) 竄改簽章測試 → rejected
        $this->postJson("/admin/subscriptions/{$sub->id}/mock-payment/simulate", ['scenario' => 'tampered_signature'])
            ->assertOk()
            ->assertJson(['rejected' => true]);

        // 4) 模擬下期扣款失敗 → 產生 issued 帳單並轉 past_due
        $this->postJson("/admin/subscriptions/{$sub->id}/mock-payment/simulate", ['scenario' => 'renew_failed'])
            ->assertOk()
            ->assertJsonPath('invoice.status', 'issued')
            ->assertJsonPath('subscription.status', 'past_due');

        // 5) 快轉逾期停權 → suspended
        $this->postJson("/admin/subscriptions/{$sub->id}/mock-payment/simulate", ['scenario' => 'dunning_overdue'])
            ->assertOk()
            ->assertJsonPath('subscription.status', 'suspended');
    }
}
