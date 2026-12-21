<?php

namespace Tests\Feature\Security;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Services\AuditLogger;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 機密的生命週期:不外流到稽核表、APP_KEY 可以輪換、遺失 2FA 裝置有救援路徑(C4)。
 */
class SecretHygieneTest extends TestCase
{
    public function test_停用_2fa_時稽核不會記下_secret_與備援碼(): void
    {
        // getOriginal() 會套 encrypted cast:沒排除的話,舊的 secret 會以「解密後」的樣子寫進稽核表。
        $agent = $this->actingAsAgent();
        $agent->forceFill(['totp_recovery_codes' => ['hash-1'], 'password' => 'secret-password'])->save();

        $agent->forceFill(['totp_secret' => null, 'totp_confirmed_at' => null, 'totp_recovery_codes' => null])->save();
        AuditLogger::record('agent.2fa_disabled', $agent);

        $changes = (string) json_encode(AuditLog::where('action', 'agent.2fa_disabled')->latest('id')->firstOrFail()->changes);
        $this->assertStringNotContainsString('totp_secret', $changes);
        $this->assertStringNotContainsString('totp_recovery_codes', $changes);
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $changes);
        $this->assertStringContainsString('totp_confirmed_at', $changes);   // 非機密的狀態變化照記
    }

    public function test_app_key_輪換後重新加密_只靠新金鑰就解得開(): void
    {
        $agent = Agent::factory()->create([
            'totp_secret' => 'ROTATEME2345ROTATEME2345',
            'totp_confirmed_at' => now(),
            'totp_recovery_codes' => ['hashed-code'],
        ]);

        // 換金鑰:新的當 APP_KEY,舊的放進 previous_keys(解密時會逐一嘗試)。
        $oldKey = (string) config('app.key');
        $newKey = 'base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher')));
        config(['app.key' => $newKey, 'app.previous_keys' => [$oldKey]]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');

        $this->assertSame(0, Artisan::call('secrets:reencrypt'));

        $onlyNew = new Encrypter(base64_decode(substr($newKey, 7)), (string) config('app.cipher'));
        $raw = DB::table('agents')->where('id', $agent->id)->first(['totp_secret', 'totp_recovery_codes']);
        $this->assertSame('ROTATEME2345ROTATEME2345', $onlyNew->decryptString((string) $raw?->totp_secret));
        $this->assertSame(['hashed-code'], json_decode($onlyNew->decryptString((string) $raw?->totp_recovery_codes), true));
    }

    public function test_沒有舊金鑰時重新加密會整批放棄(): void
    {
        Agent::factory()->create(['totp_secret' => 'LOSTKEY2345LOSTKEY2345', 'totp_confirmed_at' => now()]);

        config(['app.key' => 'base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher'))), 'app.previous_keys' => []]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');

        $this->assertNotSame(0, Artisan::call('secrets:reencrypt'));
    }

    public function test_遺失裝置時可以從主機重設_2fa_並留稽核(): void
    {
        $agent = Agent::factory()->create(['email' => 'lost-device', 'totp_secret' => 'X', 'totp_confirmed_at' => now()]);

        $this->assertSame(0, Artisan::call('agent:reset-2fa', ['account' => 'lost-device']));

        $this->assertFalse($agent->refresh()->hasTwoFactor());
        $this->assertTrue(AuditLog::where('action', 'agent.2fa_reset')->where('target_id', $agent->id)->exists());
    }
}
