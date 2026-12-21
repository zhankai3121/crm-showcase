<?php

namespace Tests;

use App\Models\Agent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;

/**
 * 測試基底。
 *
 * 跑真實 MySQL(見 phpunit.xml 的說明):本專案有一半的防線在資料庫裡
 * (CHECK 約束、append-only trigger、嚴格 sql_mode),用 sqlite 就等於把要驗的東西換掉。
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * 權限目錄只需要同步一次(RefreshDatabase 每個測試都會重建交易,但 schema 不變)。
     *
     * @return array<string, string>
     */
    protected function setUpTraits(): array
    {
        $uses = parent::setUpTraits();

        Artisan::call('permissions:sync');

        // RBAC 角色由 DatabaseSeeder 建;測試只需要角色本身存在(權限逐項掛在測試裡)。
        foreach (['owner', 'support', 'billing'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        return $uses;
    }

    /**
     * 建一個已登入(session guard web)的管理員。
     *
     * 預設已啟用 2FA:正式設定下 owner 沒有 2FA 什麼都不能做(EnforceTwoFactorEnrollment),
     * 測試要跑在同一套規則上,而不是把關卡關掉。要測「沒有 2FA」時傳 twoFactor: false。
     *
     * @param  list<string>  $permissions
     */
    protected function actingAsAgent(string $role = 'owner', array $permissions = [], bool $twoFactor = true): Agent
    {
        $agent = Agent::factory()->create([
            'status' => 'active',
            'must_change_credentials' => false,
            'totp_secret' => $twoFactor ? 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP' : null,
            'totp_confirmed_at' => $twoFactor ? now() : null,
        ]);
        if ($role !== '') {
            $agent->assignRole($role);
        }
        foreach ($permissions as $permission) {
            $agent->givePermissionTo($permission);
        }

        $this->actingAs($agent, 'web');

        return $agent;
    }
}
