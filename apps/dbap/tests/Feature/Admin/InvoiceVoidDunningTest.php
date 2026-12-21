<?php

namespace Tests\Feature\Admin;

use App\Models\Invoice;
use App\Models\Subscription;
use Tests\TestCase;

/**
 * 作廢帳單後立刻重評催繳(P2-2)。
 *
 * 作廢 = 這筆不用收了。不在當下重評的話,因它停權的訂閱要等每日 `billing:dunning` 才復權,
 * 客戶最長被多擋 24 小時——而管理員以為按下作廢就處理完了。
 */
class InvoiceVoidDunningTest extends TestCase
{
    public function test_作廢唯一未付帳單後訂閱自動復權(): void
    {
        $this->actingAsAgent();
        $subscription = Subscription::factory()->create([
            'status' => 'suspended',
            'delinquent_at' => now()->subDays(3),    // 催繳造成的停權
        ]);
        $invoice = Invoice::factory()->create([
            'subscription_id' => $subscription->id,
            'status' => 'issued',
        ]);

        $this->postJson("/admin/invoices/{$invoice->id}/void")->assertOk();

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertNull($subscription->delinquent_at);
    }

    public function test_手動停權的訂閱不會因作廢帳單而復權(): void
    {
        // delinquent_at 為 null = 管理員手動停權,與欠費無關 → 不該被自動恢復。
        $this->actingAsAgent();
        $subscription = Subscription::factory()->create([
            'status' => 'suspended',
            'delinquent_at' => null,
        ]);
        $invoice = Invoice::factory()->create([
            'subscription_id' => $subscription->id,
            'status' => 'issued',
        ]);

        $this->postJson("/admin/invoices/{$invoice->id}/void")->assertOk();

        $this->assertSame('suspended', $subscription->refresh()->status);
    }
}
