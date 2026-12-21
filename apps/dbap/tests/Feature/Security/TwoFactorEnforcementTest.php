<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/**
 * 強制指定角色啟用兩步驟驗證(D5)。
 *
 * 後台對全網公開:只靠密碼的 owner 帳號外洩 = 整個平台被接管。
 * 關卡在伺服器端,前端的導轉只是 UI。
 */
class TwoFactorEnforcementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.require_2fa_roles' => ['owner']]);
    }

    public function test_未啟用_2fa_的_owner_什麼都不能做(): void
    {
        $this->actingAsAgent('owner', twoFactor: false);

        $this->getJson('/admin/members')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'TWO_FACTOR_ENROLLMENT_REQUIRED');
        $this->getJson('/admin/dashboard')->assertStatus(403);
    }

    public function test_未啟用時仍可以進帳號設定去啟用(): void
    {
        $this->actingAsAgent('owner', twoFactor: false);

        $this->getJson('/admin/me')
            ->assertOk()
            ->assertJsonPath('agent.two_factor_required', true)
            ->assertJsonPath('agent.two_factor_enabled', false);
        $this->getJson('/admin/account/2fa')->assertOk();
        $this->postJson('/admin/account/2fa')->assertOk();   // 開始啟用
    }

    public function test_啟用後放行(): void
    {
        $this->actingAsAgent('owner');

        $this->getJson('/admin/members')->assertOk();
        $this->getJson('/admin/me')->assertJsonPath('agent.two_factor_enabled', true);
    }

    public function test_不在名單內的角色不受影響(): void
    {
        $this->actingAsAgent('support', ['members.view'], twoFactor: false);

        $this->getJson('/admin/members')->assertOk();
        $this->getJson('/admin/me')->assertJsonPath('agent.two_factor_required', false);
    }

    public function test_名單設為空就不強制(): void
    {
        config(['auth.require_2fa_roles' => []]);
        $this->actingAsAgent('owner', twoFactor: false);

        $this->getJson('/admin/members')->assertOk();
    }
}
