<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\EnforceTwoFactorEnrollment;
use App\Models\SystemSetting;
use Tests\TestCase;

/**
 * 全站統一兩步驟驗證設定(由 owner 於系統設定開關,且不封鎖未綁定者操作後台)。
 */
class TwoFactorEnforcementTest extends TestCase
{
    public function test_預設關閉時不封鎖任何管理員(): void
    {
        $this->actingAsAgent('owner', twoFactor: false);
        $this->getJson('/admin/members')->assertOk();
        $this->getJson('/admin/me')
            ->assertOk()
            ->assertJsonPath('agent.two_factor_required', false);

        $this->actingAsAgent('support', ['members.view'], twoFactor: false);
        $this->getJson('/admin/members')->assertOk();
        $this->getJson('/admin/me')
            ->assertOk()
            ->assertJsonPath('agent.two_factor_required', false);
    }

    public function test_全站啟用後未綁定_2fa_的管理員仍可正常使用後台(): void
    {
        SystemSetting::set(EnforceTwoFactorEnrollment::SETTING_KEY, true);

        $this->actingAsAgent('owner', twoFactor: false);
        $this->getJson('/admin/members')->assertOk();
        $this->getJson('/admin/dashboard')->assertOk();
        $this->getJson('/admin/me')
            ->assertOk()
            ->assertJsonPath('agent.two_factor_required', false)
            ->assertJsonPath('agent.two_factor_enabled', false);
        $this->getJson('/admin/account/2fa')
            ->assertOk()
            ->assertJsonPath('global_enabled', true);

        $this->actingAsAgent('support', ['members.view'], twoFactor: false);
        $this->getJson('/admin/members')->assertOk();
    }

    public function test_owner_可透過系統設定切換全站_2fa_且不影響其他設定(): void
    {
        $this->actingAsAgent('owner');
        SystemSetting::set('discord_webhook_url', 'https://discord.com/api/webhooks/123/abc');

        $this->getJson('/admin/system/settings')
            ->assertOk()
            ->assertJsonPath('admin_2fa_enabled', false);

        $this->putJson('/admin/system/settings', ['admin_2fa_enabled' => true])
            ->assertOk()
            ->assertJsonPath('admin_2fa_enabled', true)
            ->assertJsonPath('discord_webhook_url', 'https://discord.com/api/webhooks/123/abc');

        $this->putJson('/admin/system/settings', ['admin_2fa_enabled' => false])
            ->assertOk()
            ->assertJsonPath('admin_2fa_enabled', false);
    }

    public function test_非_owner_不能修改全站_2fa_設定(): void
    {
        $this->actingAsAgent('support', ['members.view'], twoFactor: false);

        $this->putJson('/admin/system/settings', ['admin_2fa_enabled' => true])
            ->assertStatus(403);
    }
}
