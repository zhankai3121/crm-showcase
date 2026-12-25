<?php

namespace Tests\Feature\Billing;

use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\BillingService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * 商用訂閱完整進階流程測試:
 *   1. 公開定價 → 自助註冊 → 結帳開通 → 自動發放第一把 API Key + 紀錄末四碼
 *   2. 期末取消 → 恢復自動續訂 → 再次期末取消 → 到期關帳終止不續扣
 *   3. 期中升級補差額(Proration)預覽 + 結帳即時生效
 *   4. 預約下期降級 → 到期關帳自動切換至低價方案並按新價開帳
 *   5. $0 換卡授權更新卡片末四碼
 *   6. 會員自助維護 B2B 統編與 B2C 載具
 *   7. 管理端部分退款(開折讓單 AL)與一次全額退款(發票作廢 voided)
 */
class CommercialSubscriptionFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payment.mock.enabled' => true,
            'payment.mock.secret' => 'commercial-test-secret',
            'payment.mock.einvoice_auto_issue' => true,
        ]);
    }

    public function test_公開定價_自助註冊_結帳開通並自動配發第一把_api_key(): void
    {
        $plan = Plan::factory()->create([
            'code' => 'starter_pub',
            'name' => '入門版',
            'price_monthly' => 600,
            'currency' => 'TWD',
            'status' => 'active',
            'is_public' => true,
        ]);

        // 1) 未登入訪客瀏覽公開定價
        $this->getJson('/member/public-plans')
            ->assertOk()
            ->assertJsonFragment(['code' => 'starter_pub']);

        // 2) 自助註冊 → 尚未驗證不可登入;驗證 6 位數驗證碼後才自動登入 session
        $registered = $this->postJson('/member/register', [
            'name' => '王小明',
            'email' => 'ming@example.com',
            'company' => '測試科技',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])
            ->assertCreated()
            ->assertJsonPath('requires_verification', true)
            ->assertJsonPath('email', 'ming@example.com')
            ->json();

        // 未驗證前不能登入
        $this->postJson('/member/login', [
            'email' => 'ming@example.com',
            'password' => 'Password123!',
        ])->assertForbidden();

        // 輸入正確 6 碼驗證碼完成驗證並登入
        $code = (string) ($registered['sandbox_verification_code'] ?? '');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $this->postJson('/member/verify-email', [
            'email' => 'ming@example.com',
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonPath('member.email', 'ming@example.com');

        // 3) 建立結帳單並在假收銀台以 Mastercard 5555 付款成功
        $tradeNo = (string) $this->postJson('/member/checkout/subscribe', ['plan_id' => $plan->id])
            ->assertCreated()
            ->json('transaction.merchant_trade_no');

        $submitted = $this->postJson("/member/mock-gateway/transactions/{$tradeNo}/submit", [
            'scenario' => 'success',
            'card_brand' => 'Mastercard',
            'card_last4' => '5555',
            'card_exp' => '08/2028',
        ])
            ->assertOk()
            ->assertJsonPath('transaction.status', 'paid')
            ->json();

        // 自動發放第一把 API Key(明文 sk_live_...)
        $this->assertStringStartsWith('sk_live_', (string) ($submitted['auto_issued_api_key']['plaintext'] ?? ''));

        $member = Member::where('email', 'ming@example.com')->firstOrFail();
        $sub = Subscription::where('member_id', $member->id)->firstOrFail();
        $this->assertSame('active', $sub->status);
        $this->assertSame('Mastercard', $sub->card_brand);
        $this->assertSame('5555', $sub->card_last4);
        $this->assertSame(1, $sub->apiKeys()->count());

        $invoice = Invoice::where('subscription_id', $sub->id)->firstOrFail();
        $this->assertSame('issued', $invoice->einvoice_status);
    }

    public function test_期末取消保留服務_可反悔恢復_到期關帳後終止不續扣(): void
    {
        $member = Member::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $this->actingAs($member, 'member');

        $sub = Subscription::factory()->create([
            'member_id' => $member->id,
            'status' => 'active',
            'gateway' => 'mock',
        ]);
        Invoice::factory()->create([
            'subscription_id' => $sub->id,
            'period_start' => $sub->current_period_start,
            'period_end' => $sub->current_period_end,
            'status' => 'paid',
            'gateway_invoice_ref' => 'MOCKTRD_INIT',
        ]);

        // 1) 預設為期末取消:仍維持 active
        $this->postJson("/member/subscriptions/{$sub->id}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('cancel_at_period_end', true);

        // 2) 反悔恢復自動續訂
        $this->postJson("/member/subscriptions/{$sub->id}/reactivate")
            ->assertOk()
            ->assertJsonPath('cancel_at_period_end', false);

        // 3) 再次預約期末取消,接著到期關帳 → 轉 canceled 且不開下期月費帳單
        $this->postJson("/member/subscriptions/{$sub->id}/cancel")->assertOk();

        $closed = app(BillingService::class)->closePeriod($sub->refresh(), force: true);
        $this->assertTrue($closed['closed']);
        $this->assertTrue($closed['canceled_at_end'] ?? false);
        $this->assertNull($closed['invoice']);

        $sub->refresh();
        $this->assertSame('canceled', $sub->status);
        $this->assertFalse($sub->cancel_at_period_end);
        $this->assertNotNull($sub->canceled_at);
    }

    public function test_期中升級按比例補差額並即時切換方案(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-16T00:00:00Z'));

        try {
            $basic = Plan::factory()->create(['price_monthly' => 1000, 'currency' => 'TWD', 'status' => 'active', 'is_public' => true]);
            $pro = Plan::factory()->create(['price_monthly' => 2400, 'currency' => 'TWD', 'status' => 'active', 'is_public' => true]);

            $member = Member::factory()->create(['status' => 'active', 'must_change_password' => false]);
            $this->actingAs($member, 'member');

            $sub = Subscription::factory()->create([
                'member_id' => $member->id,
                'plan_id' => $basic->id,
                'status' => 'active',
                'gateway' => 'mock',
                'current_period_start' => Carbon::parse('2026-06-01T00:00:00Z'),
                'current_period_end' => Carbon::parse('2026-07-01T00:00:00Z'),
            ]);

            // 1) 預覽升級差額:剩一半(15/30) → 2400*0.5 - 1000*0.5 = 700.00
            $this->getJson("/member/plans/{$pro->id}/change-preview")
                ->assertOk()
                ->assertJson([
                    'mode' => 'upgrade',
                    'amount' => '700.00',
                    'credit_amount' => '500.00',
                    'new_period_cost' => '1200.00',
                ]);

            // 2) 建立升級補差額結帳單並付款
            $created = $this->postJson('/member/checkout/subscribe', ['plan_id' => $pro->id])
                ->assertCreated()
                ->assertJsonPath('transaction.type', 'upgrade')
                ->assertJsonPath('transaction.amount', '700.00')
                ->json();

            $tradeNo = (string) $created['transaction']['merchant_trade_no'];
            $this->postJson("/member/mock-gateway/transactions/{$tradeNo}/submit", ['scenario' => 'success'])
                ->assertOk()
                ->assertJsonPath('transaction.status', 'paid');

            $sub->refresh();
            $this->assertSame($pro->id, $sub->plan_id);
            $this->assertTrue($sub->current_period_end->equalTo(Carbon::parse('2026-07-01T00:00:00Z')));

            $invoice = Invoice::where('subscription_id', $sub->id)->latest('id')->firstOrFail();
            $this->assertSame('700.00', $invoice->total_amount);
            $this->assertSame('paid', $invoice->status);
            $this->assertMatchesRegularExpression('/^MK\d{8}$/', (string) $invoice->einvoice_number);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_預約下期降級並於關帳推進週期時生效(): void
    {
        $basic = Plan::factory()->create(['price_monthly' => 500, 'currency' => 'TWD', 'status' => 'active', 'is_public' => true]);
        $pro = Plan::factory()->create(['price_monthly' => 2000, 'currency' => 'TWD', 'status' => 'active', 'is_public' => true]);

        $member = Member::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $this->actingAs($member, 'member');

        $sub = Subscription::factory()->create([
            'member_id' => $member->id,
            'plan_id' => $pro->id,
            'status' => 'active',
            'gateway' => 'mock',
        ]);
        Invoice::factory()->create([
            'subscription_id' => $sub->id,
            'period_start' => $sub->current_period_start,
            'period_end' => $sub->current_period_end,
            'status' => 'paid',
            'gateway_invoice_ref' => 'MOCKTRD_PRO',
        ]);

        // 降級不能直接走立即結帳
        $this->postJson('/member/checkout/subscribe', ['plan_id' => $basic->id])->assertStatus(422);

        // 預約下期降級
        $this->postJson("/member/subscriptions/{$sub->id}/schedule-downgrade", ['plan_id' => $basic->id])
            ->assertOk()
            ->assertJsonPath('scheduled_plan.id', $basic->id);

        // 關帳推進到下一期 → 切換至 basic 且新帳單月費為 500.00
        $closed = app(BillingService::class)->closePeriod($sub->refresh(), force: true);
        $this->assertTrue($closed['closed']);
        $this->assertSame('500.00', $closed['invoice']?->flat_amount);

        $sub->refresh();
        $this->assertSame($basic->id, $sub->plan_id);
        $this->assertNull($sub->scheduled_plan_id);
    }

    public function test_更換綁定信用卡不收費並更新末四碼(): void
    {
        $member = Member::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $this->actingAs($member, 'member');

        $sub = Subscription::factory()->create([
            'member_id' => $member->id,
            'status' => 'active',
            'gateway' => 'mock',
            'card_brand' => 'Visa',
            'card_last4' => '4242',
            'card_exp' => '12/2029',
        ]);

        $tradeNo = (string) $this->postJson("/member/subscriptions/{$sub->id}/payment-method")
            ->assertCreated()
            ->assertJsonPath('transaction.type', 'card_update')
            ->assertJsonPath('transaction.amount', '0.00')
            ->json('transaction.merchant_trade_no');

        $this->postJson("/member/mock-gateway/transactions/{$tradeNo}/submit", [
            'scenario' => 'success',
            'card_brand' => 'JCB',
            'card_last4' => '3530',
            'card_exp' => '05/2030',
        ])
            ->assertOk()
            ->assertJsonPath('webhook_result.event_type', 'card.updated');

        $sub->refresh();
        $this->assertSame('JCB', $sub->card_brand);
        $this->assertSame('3530', $sub->card_last4);
        $this->assertSame('05/2030', $sub->card_exp);
        $this->assertSame(0, Invoice::where('subscription_id', $sub->id)->count());
    }

    public function test_會員自助更新統編與手機條碼載具(): void
    {
        $member = Member::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $this->actingAs($member, 'member');

        // B2B 缺統編 → 422
        $this->putJson('/member/billing-profile', [
            'invoice_type' => 'b2b',
            'carrier_type' => 'none',
        ])->assertStatus(422);

        // B2B 合法 8 碼統編 → 200
        $this->putJson('/member/billing-profile', [
            'company' => '甲乙科技',
            'invoice_type' => 'b2b',
            'tax_id' => '12345678',
            'carrier_type' => 'none',
        ])
            ->assertOk()
            ->assertJson([
                'invoice_type' => 'b2b',
                'tax_id' => '12345678',
                'carrier_type' => 'none',
            ]);

        // B2C 手機條碼格式錯誤 → 422
        $this->putJson('/member/billing-profile', [
            'invoice_type' => 'b2c',
            'carrier_type' => 'mobile',
            'carrier_code' => 'BADCODE',
        ])->assertStatus(422);

        // B2C 手機條碼合法 → 200 且清掉 tax_id
        $this->putJson('/member/billing-profile', [
            'invoice_type' => 'b2c',
            'carrier_type' => 'mobile',
            'carrier_code' => '/ab12345',
        ])
            ->assertOk()
            ->assertJson([
                'invoice_type' => 'b2c',
                'tax_id' => null,
                'carrier_type' => 'mobile',
                'carrier_code' => '/AB12345',
            ]);
    }

    public function test_管理端部分退款開折讓單與一次全額退款發票作廢(): void
    {
        $this->actingAsAgent();

        // 案例 1:部分退款 → einvoice_status = credited + AL 折讓單號
        $partialInv = Invoice::factory()->create([
            'status' => 'paid',
            'flat_amount' => 1000,
            'overage_amount' => 0,
            'total_amount' => 1000,
            'einvoice_number' => 'MK11112222',
            'einvoice_status' => 'issued',
        ]);

        $this->postJson("/admin/invoices/{$partialInv->id}/refund", [
            'amount' => 300,
            'reason' => '計費調整折讓',
        ])
            ->assertOk()
            ->assertJsonPath('refunded_amount', '300.00')
            ->assertJsonPath('einvoice_status', 'credited');

        $partialInv->refresh();
        $this->assertMatchesRegularExpression('/^AL\d{8}$/', (string) $partialInv->einvoice_allowance_number);

        // 超退餘額(剩 700 退 800)→ 422
        $this->postJson("/admin/invoices/{$partialInv->id}/refund", [
            'amount' => 800,
            'reason' => '超額測試',
        ])->assertStatus(422);

        // 案例 2:一次全額退款 → 原發票作廢 voided
        $fullInv = Invoice::factory()->create([
            'status' => 'paid',
            'flat_amount' => 1500,
            'overage_amount' => 0,
            'total_amount' => 1500,
            'einvoice_number' => 'MK33334444',
            'einvoice_status' => 'issued',
        ]);

        $this->postJson("/admin/invoices/{$fullInv->id}/refund", [
            'reason' => '七日內全額退費',
        ])
            ->assertOk()
            ->assertJsonPath('refunded_amount', '1500.00')
            ->assertJsonPath('einvoice_status', 'voided');

        $this->assertNull($fullInv->refresh()->einvoice_allowance_number);
    }
}
