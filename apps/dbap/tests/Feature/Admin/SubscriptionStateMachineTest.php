<?php

namespace Tests\Feature\Admin;

use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 訂閱狀態機(08-測試 C5.1:狀態機矩陣照表生成,逐格測,不抽測)。
 *
 * 每一格都問同一件事:從這個狀態做這個動作,應該成功還是被擋?
 * 「被擋」的那些格子才是重點——沒有守衛的狀態機會讓已取消的訂閱被恢復、
 * 已停權的訂閱被重複停權而多寫一次稽核。
 */
class SubscriptionStateMachineTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: bool, 3: string}> */
    public static function matrix(): array
    {
        // [起始狀態, 動作, 是否應成功, 成功後的狀態]
        return [
            'active → suspend' => ['active', 'suspend', true, 'suspended'],
            'trialing → suspend' => ['trialing', 'suspend', true, 'suspended'],
            'past_due → suspend' => ['past_due', 'suspend', true, 'suspended'],
            'suspended → suspend' => ['suspended', 'suspend', false, 'suspended'],
            'canceled → suspend' => ['canceled', 'suspend', false, 'canceled'],

            'suspended → resume' => ['suspended', 'resume', true, 'active'],
            'active → resume' => ['active', 'resume', false, 'active'],
            'canceled → resume' => ['canceled', 'resume', false, 'canceled'],
            'past_due → resume' => ['past_due', 'resume', false, 'past_due'],

            'active → cancel' => ['active', 'cancel', true, 'canceled'],
            'suspended → cancel' => ['suspended', 'cancel', true, 'canceled'],
            'canceled → cancel' => ['canceled', 'cancel', false, 'canceled'],
        ];
    }

    #[DataProvider('matrix')]
    public function test_狀態轉移守衛(string $from, string $action, bool $shouldSucceed, string $expected): void
    {
        $this->actingAsAgent();
        $sub = Subscription::factory()->create(['status' => $from]);

        $response = $this->postJson("/admin/subscriptions/{$sub->id}/{$action}");

        if ($shouldSucceed) {
            $response->assertOk();
        } else {
            $response->assertStatus(422);
        }

        // 斷言以資料庫為準(鐵律一):畫面對、狀態錯是最危險的 bug
        $this->assertSame($expected, $sub->refresh()->status);
    }

    public function test_恢復訂閱會清掉取消時間(): void
    {
        $this->actingAsAgent();
        $sub = Subscription::factory()->create(['status' => 'suspended', 'canceled_at' => now()]);

        $this->postJson("/admin/subscriptions/{$sub->id}/resume")->assertOk();

        $this->assertNull($sub->refresh()->canceled_at);
    }

    public function test_封存的方案不能開新訂閱(): void
    {
        $this->actingAsAgent();
        $plan = Plan::factory()->create(['status' => 'archived']);
        $member = Member::factory()->create();

        $this->postJson('/admin/subscriptions', [
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'current_period_start' => now()->toDateString(),
            'current_period_end' => now()->addMonth()->toDateString(),
        ])->assertStatus(422);

        $this->assertDatabaseCount('subscriptions', 0);
    }
}
