<?php

namespace App\Services;

use App\Models\Agent;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * 後台兩步驟驗證(TOTP,RFC 6238)。
 *
 * 設計上的三個取捨:
 *   1. **確認後才算啟用**:產生 secret 只是「準備中」,要先送對一次驗證碼才寫
 *      totp_confirmed_at。否則使用者掃錯 QR 就會把自己鎖在門外。
 *   2. **備援碼是雜湊存的**:它等同密碼(能單獨過 2FA),所以跟密碼一樣不留明文,
 *      而且用過即刪。
 *   3. **窗口 ±1**:容許 30 秒的時鐘偏移。再寬就等於把暴力破解的空間放大。
 */
class TwoFactorService
{
    private const WINDOW = 1;

    private const RECOVERY_CODE_COUNT = 8;

    public function __construct(private readonly Google2FA $engine) {}

    public function generateSecret(): string
    {
        return $this->engine->generateSecretKey(32);
    }

    /** 給驗證器 App 掃的 otpauth:// URI(內含 secret,只在啟用流程回一次)。 */
    public function provisioningUri(Agent $agent, string $secret): string
    {
        return $this->engine->getQRCodeUrl(
            (string) config('app.name'),
            $agent->email,
            $secret,
        );
    }

    public function verify(string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== 6) {
            return false;
        }

        return $this->engine->verifyKey($secret, $code, self::WINDOW) !== false;
    }

    /**
     * 產生備援碼:回傳 [明文(只顯示這一次), 雜湊(存資料庫)]。
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public function generateRecoveryCodes(): array
    {
        $plain = [];
        $hashed = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $code = Str::lower(Str::random(5).'-'.Str::random(5));
            $plain[] = $code;
            $hashed[] = Hash::make($code);
        }

        return [$plain, $hashed];
    }

    /** 用掉一組備援碼:對上就從清單移除(用過即失效)並回 true。 */
    public function consumeRecoveryCode(Agent $agent, string $input): bool
    {
        $hashedCodes = is_array($agent->totp_recovery_codes) ? array_values($agent->totp_recovery_codes) : [];

        foreach ($hashedCodes as $i => $hash) {
            if (Hash::check($input, $hash)) {
                unset($hashedCodes[$i]);
                $agent->forceFill(['totp_recovery_codes' => array_values($hashedCodes)])->save();

                return true;
            }
        }

        return false;
    }
}
