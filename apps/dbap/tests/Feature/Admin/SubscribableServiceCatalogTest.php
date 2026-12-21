<?php

namespace Tests\Feature\Admin;

use App\Models\Feature;
use App\Models\Member;
use App\Models\Plan;
use Tests\TestCase;

/**
 * Agent 後台新增供訂閱服務(features)→ 建立/上架方案(plans + quotas)→ 會員端自助訂閱完整鏈路測試。
 */
class SubscribableServiceCatalogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payment.mock.enabled' => true,
            'payment.mock.secret' => 'catalog-test-secret',
        ]);
    }

    public function test_管理員新增服務並綁進公開方案後_會員看得到且能結帳訂閱(): void
    {
        $this->actingAsAgent();

        // 1) Agent 手動新增供訂閱的服務模組
        $featureId = (int) $this->postJson('/admin/features', [
            'code' => 'ai_translate',
            'name' => 'AI 多語翻譯',
            'unit' => 'characters',
            'mode' => 'sync',
            'status' => 'active',
            'description' => '高品質即時文件翻譯 API',
        ])
            ->assertCreated()
            ->assertJsonPath('code', 'ai_translate')
            ->assertJsonPath('manifest.source', 'manual')
            ->assertJsonPath('manifest.description', '高品質即時文件翻譯 API')
            ->json('id');

        // 2) Agent 建立公開方案並綁定該服務配額
        $planId = (int) $this->postJson('/admin/plans', [
            'code' => 'translator_pro',
            'name' => '翻譯專業版',
            'description' => '含每月 10 萬字翻譯額度,超量彈性計費',
            'price_monthly' => 1290,
            'currency' => 'TWD',
            'is_public' => true,
            'quotas' => [
                [
                    'feature_id' => $featureId,
                    'included_quota' => 100000,
                    'overage_unit_price' => 0.005,
                    'overage_block_size' => 1000,
                ],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('is_public', true)
            ->assertJsonPath('description', '含每月 10 萬字翻譯額度,超量彈性計費')
            ->json('id');

        // 3) 會員端看得到此公開方案(含服務說明與配額)並可建立結帳單
        $member = Member::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $this->actingAs($member, 'member');

        $this->getJson('/member/plans')
            ->assertOk()
            ->assertJsonFragment([
                'code' => 'translator_pro',
                'name' => '翻譯專業版',
                'description' => '含每月 10 萬字翻譯額度,超量彈性計費',
            ])
            ->assertJsonFragment([
                'feature_code' => 'ai_translate',
                'feature_description' => '高品質即時文件翻譯 API',
            ]);

        $this->postJson('/member/checkout/subscribe', ['plan_id' => $planId])
            ->assertCreated()
            ->assertJsonPath('transaction.plan_id', $planId);
    }

    public function test_未上架的私有方案在會員端隱藏且不可自助訂閱(): void
    {
        $this->actingAsAgent();

        $privatePlanId = (int) $this->postJson('/admin/plans', [
            'code' => 'enterprise_private',
            'name' => '企業客製專約',
            'price_monthly' => 9900,
            'is_public' => false,
        ])
            ->assertCreated()
            ->assertJsonPath('is_public', false)
            ->json('id');

        $member = Member::factory()->create(['status' => 'active', 'must_change_password' => false]);
        $this->actingAs($member, 'member');

        $this->getJson('/member/plans')
            ->assertOk()
            ->assertJsonMissing(['code' => 'enterprise_private']);

        // 即使直接猜 plan_id 打結帳端點也要被擋下(422)
        $this->postJson('/member/checkout/subscribe', ['plan_id' => $privatePlanId])
            ->assertStatus(422);

        // 管理員改為上架後 → 會員立刻看得到
        $this->actingAsAgent();
        $this->putJson("/admin/plans/{$privatePlanId}", ['is_public' => true])
            ->assertOk()
            ->assertJsonPath('is_public', true);

        $this->actingAs($member, 'member');
        $this->getJson('/member/plans')
            ->assertOk()
            ->assertJsonFragment(['code' => 'enterprise_private']);
    }

    public function test_沒有_features_manage_權限不能新增服務(): void
    {
        $this->actingAsAgent(role: 'support', permissions: ['features.view']);

        $this->postJson('/admin/features', [
            'code' => 'unauthorized_svc',
            'name' => '未授權服務',
            'unit' => 'requests',
            'mode' => 'sync',
        ])->assertForbidden();

        $this->assertNull(Feature::where('code', 'unauthorized_svc')->first());
    }

    public function test_重複的服務代碼會被驗證擋下(): void
    {
        $this->actingAsAgent();
        Feature::factory()->create(['code' => 'dup_service']);

        $this->postJson('/admin/features', [
            'code' => 'dup_service',
            'name' => '重複服務',
            'unit' => 'requests',
            'mode' => 'sync',
        ])->assertStatus(422);

        $this->assertSame(1, Plan::where('code', 'dup_service')->count() + Feature::where('code', 'dup_service')->count());
    }
}
