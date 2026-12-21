<?php

namespace App\Support;

use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * 登入失敗的統一處理(04-後端 C4.3 / BE-31)。
 *
 * 兩件事都必須做,少一件就等於公開了「這個帳號存在」:
 *   1. 訊息一致 —— 帳號不存在、密碼錯誤、帳號停用,對外都是同一句話。
 *   2. 時間一致 —— 帳號不存在時仍然算一次 bcrypt。否則「秒回 = 沒這個帳號」,
 *      拿一份 email 清單就能篩出哪些是客戶。
 */
final class LoginGuard
{
    /** 固定成本的假雜湊:帳號不存在時拿它跑一次 Hash::check,把回應時間拉平。 */
    private const DUMMY_HASH = '$2y$12$jiAicniV.edULZYpf3jJHurD1MdcOR/0FKDl8cexAQRDDao/xQ3pq';

    public const MESSAGE = '帳號或密碼錯誤。';

    /** 密碼比對;$hashed 為 null(帳號不存在 / 尚未設密碼)時仍照跑一次固定成本的比對。 */
    public static function passwordMatches(string $plain, ?string $hashed): bool
    {
        if ($hashed === null || $hashed === '') {
            Hash::check($plain, self::DUMMY_HASH);

            return false;
        }

        return Hash::check($plain, $hashed);
    }

    /** @throws ValidationException */
    public static function fail(): never
    {
        throw ValidationException::withMessages(['email' => [self::MESSAGE]]);
    }
}
