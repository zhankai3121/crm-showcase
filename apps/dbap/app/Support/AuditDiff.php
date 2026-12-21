<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use SplObjectStorage;

/**
 * 請求範圍內暫存模型的「更新前後變更」。
 *
 * Eloquent 在 save() 後會 syncOriginal(),事後就拿不到舊值。
 * 故在 `eloquent.updating` 事件當下(尚未存)擷取 old/new 暫存於此,
 * 待該請求稍後 AuditLogger::record($model) 時取出寫進稽核。
 */
class AuditDiff
{
    /** 不記入變更詳情的敏感 / 噪音欄位。 */
    private const REDACT = ['password', 'remember_token', 'key_hash', 'updated_at', 'created_at'];

    private static ?SplObjectStorage $store = null;

    private static function store(): SplObjectStorage
    {
        return self::$store ??= new SplObjectStorage;
    }

    /** 在 updating 事件擷取此次 dirty 的前後值。 */
    public static function capture(Model $model): void
    {
        $dirty = $model->getDirty();

        $old = [];
        $new = [];
        foreach ($dirty as $key => $value) {
            // model 的 $hidden 也一律不記:它們被藏起來就是因為不能外流(例如 agents.totp_secret)。
            // getOriginal() 會套 cast —— encrypted 欄位拿到的是「解密後」的舊值,不擋就是把
            // 2FA secret 明文寫進任何 audit.view 都讀得到的稽核表。
            if (in_array($key, self::REDACT, true) || in_array($key, $model->getHidden(), true)) {
                continue;
            }
            $original = $model->getOriginal($key);
            if ($original === $value) {
                continue;   // 沒真的變(型別轉換後相等)
            }
            $old[$key] = $original;
            $new[$key] = $value;
        }

        if ($new !== []) {
            self::store()->offsetSet($model, ['old' => $old, 'new' => $new]);
        }
    }

    /** 取出並清除某模型暫存的變更(沒有則 null)。 */
    public static function pull(Model $model): ?array
    {
        $store = self::store();
        if (! $store->offsetExists($model)) {
            return null;
        }
        $diff = $store->offsetGet($model);
        $store->offsetUnset($model);

        return $diff;
    }
}
