<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\SystemSetting;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

/**
 * 開發用種子。CONTRACTS §5。
 * 冪等:用 firstOrCreate / updateOrCreate,可重複 seed 不爆唯一鍵。
 *
 * 目前狀態:只種「平台外殼」(RBAC 角色 + owner + 系統設定)。
 * 功能、方案、訂閱、金鑰等示範資料不種;接通外部 API 模組後再補。
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedRolesAndAgent();
        $this->call(PermissionSeeder::class);
        $this->seedSystemSettings();
    }

    /**
     * RBAC 角色(owner / support / billing)+ 預設 admin。
     * 預設帳號 admin / password,帶 must_change_credentials → 首次登入強制設定自己的帳密。
     */
    private function seedRolesAndAgent(): void
    {
        foreach (['owner', 'support', 'billing'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $agent = Agent::firstOrCreate(
            ['email' => 'admin'],
            ['name' => 'Admin', 'password' => 'password', 'must_change_credentials' => true],
        );
        $agent->syncRoles('owner');

        $this->command?->info('Agent: admin / password(首次登入需設定帳密,role=owner)');
    }

    /** 系統設定預設值:webhook 留空、三服務報錯開關預設關(避免空 webhook 亂送)。 */
    private function seedSystemSettings(): void
    {
        SystemSetting::firstOrCreate(['key' => 'discord_webhook_url'], ['value' => '']);
        foreach (['dbap', 'api', 'front'] as $src) {
            SystemSetting::firstOrCreate(['key' => "report_enabled_{$src}"], ['value' => '0']);
        }
    }
}
