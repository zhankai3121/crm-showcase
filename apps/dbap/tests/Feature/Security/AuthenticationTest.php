<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\EnforceTwoFactorEnrollment;
use App\Models\Agent;
use App\Models\Member;
use App\Models\SystemSetting;
use App\Services\TwoFactorService;
use App\Support\SessionRegistry;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * 認證與 session(07-資安 C2.2 / SEC-11、04-後端 BE-31)。
 */
class AuthenticationTest extends TestCase
{
    /** @param  array<string, mixed>  $attrs */
    private function agent(array $attrs = []): Agent
    {
        return Agent::factory()->create([...[
            'email' => 'boss@example.test',
            'password' => 'correct-horse-battery',
            'status' => 'active',
            'must_change_credentials' => false,
        ], ...$attrs]);
    }

    public function test_登入成功建立_session(): void
    {
        $this->agent();

        $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'correct-horse-battery'])
            ->assertOk()
            ->assertJsonPath('agent.email', 'boss@example.test');

        $this->getJson('/admin/me')->assertOk();
    }

    public function test_錯誤密碼與不存在的帳號回同一句話(): void
    {
        $this->agent();

        $wrongPassword = $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'nope'])
            ->assertStatus(422)->json('error.message');
        $noSuchUser = $this->postJson('/admin/login', ['email' => 'ghost@example.test', 'password' => 'nope'])
            ->assertStatus(422)->json('error.message');

        // 訊息不同 = 對外公開了「這個帳號存在」(BE-31)
        $this->assertSame($wrongPassword, $noSuchUser);
    }

    public function test_停用的帳號登入時不透露自己被停用(): void
    {
        $this->agent(['status' => 'disabled']);

        $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'correct-horse-battery'])
            ->assertStatus(422)
            ->assertJsonPath('error.message', '帳號或密碼錯誤。');
    }

    public function test_登入會輪換_session_id_擋_fixation(): void
    {
        $this->agent();
        $this->get('/admin/csrf-cookie');
        $before = session()->getId();

        $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'correct-horse-battery'])->assertOk();

        $this->assertNotSame($before, session()->getId());
    }

    public function test_登出後_session_立刻失效(): void
    {
        $this->agent();
        $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'correct-horse-battery'])->assertOk();

        $this->postJson('/admin/logout')->assertOk();

        $this->getJson('/admin/me')->assertUnauthorized();
    }

    public function test_停權會員的既有_session_被撤銷(): void
    {
        $member = Member::factory()->create(['email' => 'user@example.test', 'password' => 'member-pass-123']);
        $this->postJson('/member/login', ['email' => 'user@example.test', 'password' => 'member-pass-123'])->assertOk();
        $this->getJson('/member/me')->assertOk();

        // 管理端停權 → 撤銷該會員所有 session
        $killed = SessionRegistry::flushFor('member', $member->id);

        // 斷言以資料庫為準(08-測試 鐵律一):session 列真的被刪掉了。
        // 測試 client 會沿用記憶體裡的 session 實例,所以「下一個請求變 401」在
        // 這一層看不出來——真正的請求層保證由 EnsureAccountActive 負責,見下一個測試。
        $this->assertSame(1, $killed);
        $this->assertDatabaseCount('sessions', 0);
    }

    public function test_停權後下一個請求就被擋(): void
    {
        $member = Member::factory()->create(['email' => 'user2@example.test', 'password' => 'member-pass-123']);
        $this->postJson('/member/login', ['email' => 'user2@example.test', 'password' => 'member-pass-123'])->assertOk();
        $this->getJson('/member/me')->assertOk();

        $member->update(['status' => 'suspended']);
        // 測試 process 會把已解析的 guard 使用者留在記憶體;真實請求每次都重新從 DB 取。
        $this->app['auth']->forgetGuards();

        // EnsureAccountActive:每個請求都重新確認帳號還是啟用的
        $this->getJson('/member/me')->assertUnauthorized();
    }

    public function test_撤銷只影響指定_guard_的同_id_使用者(): void
    {
        // agent id 與 member id 會撞在一起:撤銷會員不可以順手把管理員踢掉
        $agent = $this->agent();
        $member = Member::factory()->create(['email' => 'same@example.test', 'password' => 'member-pass-123']);

        $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'correct-horse-battery'])->assertOk();

        // 用會員的 guard 撤銷「同一個 id」,管理員的 session 必須毫髮無傷
        $this->assertSame(0, SessionRegistry::flushFor('member', $agent->id));
        $this->getJson('/admin/me')->assertOk();
        $this->assertNotSame($agent->id, $member->id + 1000);   // 只是讓 $member 被用到
    }

    public function test_首登未改帳密者只能打帳號設定端點(): void
    {
        $this->agent(['must_change_credentials' => true]);
        $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'correct-horse-battery'])->assertOk();

        $this->getJson('/admin/members')->assertStatus(403);
        $this->getJson('/admin/me')->assertOk();
    }

    public function test_兩步驟驗證_密碼通過後尚未登入(): void
    {
        SystemSetting::set(EnforceTwoFactorEnrollment::SETTING_KEY, true);
        $agent = $this->agent();
        $secret = app(TwoFactorService::class)->generateSecret();
        $agent->forceFill(['totp_secret' => $secret, 'totp_confirmed_at' => now()])->save();

        $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'correct-horse-battery'])
            ->assertOk()
            ->assertJson(['two_factor_required' => true]);

        // 這一步「還沒登入」:密碼外洩的攻擊者停在這裡
        $this->getJson('/admin/me')->assertUnauthorized();
    }

    public function test_全站關閉_2fa_時已綁定帳號直接登入並保留設定(): void
    {
        SystemSetting::set(EnforceTwoFactorEnrollment::SETTING_KEY, false);
        $agent = $this->agent();
        $secret = app(TwoFactorService::class)->generateSecret();
        $agent->forceFill(['totp_secret' => $secret, 'totp_confirmed_at' => now()])->save();

        $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'correct-horse-battery'])
            ->assertOk()
            ->assertJsonPath('agent.email', 'boss@example.test')
            ->assertJsonMissing(['two_factor_required' => true]);

        $this->getJson('/admin/me')->assertOk();
        // 既有的 2FA 綁定資料必須保留,日後重新啟用免重綁
        $this->assertTrue($agent->refresh()->hasTwoFactor());
    }

    public function test_兩步驟驗證_正確驗證碼才完成登入(): void
    {
        SystemSetting::set(EnforceTwoFactorEnrollment::SETTING_KEY, true);
        $agent = $this->agent();
        $twoFactor = app(TwoFactorService::class);
        $secret = $twoFactor->generateSecret();
        $agent->forceFill(['totp_secret' => $secret, 'totp_confirmed_at' => now()])->save();

        $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'correct-horse-battery'])->assertOk();

        $this->postJson('/admin/login/2fa', ['code' => '000000'])->assertStatus(422);
        $this->getJson('/admin/me')->assertUnauthorized();

        $this->postJson('/admin/login/2fa', ['code' => $this->totp($secret)])->assertOk();
        $this->getJson('/admin/me')->assertOk();
    }

    public function test_備援碼只能用一次(): void
    {
        SystemSetting::set(EnforceTwoFactorEnrollment::SETTING_KEY, true);
        $agent = $this->agent();
        $twoFactor = app(TwoFactorService::class);
        [$plain, $hashed] = $twoFactor->generateRecoveryCodes();
        $agent->forceFill([
            'totp_secret' => $twoFactor->generateSecret(),
            'totp_confirmed_at' => now(),
            'totp_recovery_codes' => $hashed,
        ])->save();

        $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'correct-horse-battery'])->assertOk();
        $this->postJson('/admin/login/2fa', ['code' => $plain[0]])->assertOk();
        $this->postJson('/admin/logout')->assertOk();

        $this->postJson('/admin/login', ['email' => 'boss@example.test', 'password' => 'correct-horse-battery'])->assertOk();
        $this->postJson('/admin/login/2fa', ['code' => $plain[0]])->assertStatus(422);

        $this->assertCount(count($plain) - 1, $agent->refresh()->totp_recovery_codes ?? []);
    }

    public function test_備援碼以雜湊儲存(): void
    {
        $agent = $this->agent();
        [$plain, $hashed] = app(TwoFactorService::class)->generateRecoveryCodes();
        $agent->forceFill(['totp_recovery_codes' => $hashed])->save();

        foreach ($agent->refresh()->totp_recovery_codes ?? [] as $stored) {
            $this->assertNotContains($stored, $plain);
        }
        $this->assertTrue(Hash::check($plain[0], $hashed[0]));
    }

    /** 產生當下時間窗的 TOTP(測試自己算,不依賴被測程式)。 */
    private function totp(string $secret): string
    {
        $map = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split(rtrim($secret, '=')) as $char) {
            $bits .= str_pad(decbin((int) strpos($map, $char)), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $bytes .= chr((int) bindec($chunk));
            }
        }
        $hash = hash_hmac('sha1', pack('N*', 0, (int) floor(time() / 30)), $bytes, true);
        $offset = ord($hash[19]) & 0xF;
        $value = ((ord($hash[$offset]) & 0x7F) << 24 | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8 | (ord($hash[$offset + 3]) & 0xFF)) % 1000000;

        return str_pad((string) $value, 6, '0', STR_PAD_LEFT);
    }
}
