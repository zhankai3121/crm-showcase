<?php

namespace Tests\Feature\Security;

use App\Models\Agent;
use App\Models\Member;
use Tests\TestCase;

/**
 * 公開展示帳號鎖定(程-5):防止訪客改掉密碼或綁定 2FA 導致其他訪客無法登入。
 */
class DemoAccountLockTest extends TestCase
{
    public function test_展示唯讀管理員禁止變更密碼與_2fa(): void
    {
        $viewer = Agent::factory()->create([
            'email' => 'viewer@showcase.test',
            'password' => 'Viewer1234!',
            'status' => 'active',
            'must_change_credentials' => false,
        ]);
        $this->actingAs($viewer, 'web');

        $this->getJson('/admin/me')
            ->assertOk()
            ->assertJsonPath('agent.account_locked', true);

        $this->putJson('/admin/account/password', [
            'current_password' => 'Viewer1234!',
            'password' => 'HackedPass123!',
            'password_confirmation' => 'HackedPass123!',
        ])->assertStatus(403)->assertJsonPath('error.code', 'DEMO_ACCOUNT_LOCKED');

        $this->putJson('/admin/account/setup', [
            'account' => 'hijacked@example.test',
            'password' => 'HackedPass123!',
            'password_confirmation' => 'HackedPass123!',
        ])->assertStatus(403)->assertJsonPath('error.code', 'DEMO_ACCOUNT_LOCKED');

        $this->postJson('/admin/account/2fa')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'DEMO_ACCOUNT_LOCKED');
    }

    public function test_一般管理員仍可正常變更密碼(): void
    {
        $agent = Agent::factory()->create([
            'email' => 'normal@example.test',
            'password' => 'OldPassword123!',
            'status' => 'active',
            'must_change_credentials' => false,
        ]);
        $this->actingAs($agent, 'web');

        $this->getJson('/admin/me')
            ->assertOk()
            ->assertJsonPath('agent.account_locked', false);

        $this->putJson('/admin/account/password', [
            'current_password' => 'OldPassword123!',
            'password' => 'NewPassword456!',
            'password_confirmation' => 'NewPassword456!',
        ])->assertOk();
    }

    public function test_展示會員帳號禁止變更密碼(): void
    {
        $member = Member::factory()->create([
            'email' => 'demo@showcase.test',
            'password' => 'Demo1234!',
            'status' => 'active',
        ]);
        $this->actingAs($member, 'member');

        $this->putJson('/member/account/password', [
            'password' => 'HackedPass123!',
            'password_confirmation' => 'HackedPass123!',
        ])->assertStatus(403)->assertJsonPath('error.code', 'DEMO_ACCOUNT_LOCKED');
    }
}
