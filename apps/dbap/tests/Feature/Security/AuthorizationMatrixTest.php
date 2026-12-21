<?php

namespace Tests\Feature\Security;

use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 惡意 / 越權使用者(08-測試 C2.6 AB 組)。「嚴謹度的一半來自這裡」——
 * 只測正常人怎麼用的測試庫,對資安零貢獻。
 *
 * 這裡照 C5.2 的做法逐格測:每個模組 × 有權限 / 無權限,不抽測。
 */
class AuthorizationMatrixTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function endpoints(): array
    {
        // [HTTP method, path, 需要的權限]
        return [
            '客戶清單' => ['get', '/admin/members', 'members.view'],
            '方案清單' => ['get', '/admin/plans', 'plans.view'],
            '功能清單' => ['get', '/admin/features', 'features.view'],
            '訂閱清單' => ['get', '/admin/subscriptions', 'subscriptions.view'],
            '金鑰清單' => ['get', '/admin/api-keys', 'apikeys.view'],
            '帳單清單' => ['get', '/admin/invoices', 'invoices.view'],
            '稽核紀錄' => ['get', '/admin/audit-logs', 'audit.view'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_沒有權限的管理員被擋(string $method, string $path, string $permission): void
    {
        // 一個什麼權限都沒有的登入帳號:前端不顯示不算數,後端必須自己擋
        $this->actingAsAgent(role: 'support');

        $this->{$method}($path)->assertForbidden();
    }

    #[DataProvider('endpoints')]
    public function test_有權限的管理員放行(string $method, string $path, string $permission): void
    {
        $this->actingAsAgent(role: 'support', permissions: [$permission]);

        $this->{$method}($path)->assertOk();
    }

    #[DataProvider('endpoints')]
    public function test_未登入一律_401(string $method, string $path, string $permission): void
    {
        $this->{$method}($path)->assertUnauthorized();
    }

    public function test_owner_通過所有權限檢查(): void
    {
        $this->actingAsAgent(role: 'owner');

        foreach (self::endpoints() as [$method, $path]) {
            $this->{$method}($path)->assertOk();
        }
    }

    public function test_被停用的管理員無法通過認證(): void
    {
        $agent = $this->actingAsAgent(role: 'owner');
        $agent->update(['status' => 'disabled']);

        // EnforceCredentialChange / auth 應該擋下停用帳號
        $this->get('/admin/members')->assertStatus(401);
    }

    public function test_會員看不到別人的資料_idor(): void
    {
        $mine = Member::factory()->create();
        $other = Member::factory()->create();
        $plan = Plan::factory()->create();
        Subscription::factory()->create(['member_id' => $mine->id, 'plan_id' => $plan->id]);
        $otherSub = Subscription::factory()->create(['member_id' => $other->id, 'plan_id' => $plan->id]);

        $this->actingAs($mine, 'member');

        // 自助端點沒有任何「用 id 指定對象」的入口:回應只會是自己的資料
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->getJson('/member/subscriptions')->assertOk()->json();
        $ids = array_column($rows, 'id');

        $this->assertNotContains($otherSub->id, $ids);
        $this->assertCount(1, $ids);
    }

    public function test_會員不能打管理端(): void
    {
        $member = Member::factory()->create();
        $this->actingAs($member, 'member');

        $this->getJson('/admin/members')->assertUnauthorized();
    }

    public function test_管理員不能用管理端身分打會員端(): void
    {
        $this->actingAsAgent(role: 'owner');

        $this->getJson('/member/overview')->assertUnauthorized();
    }
}
