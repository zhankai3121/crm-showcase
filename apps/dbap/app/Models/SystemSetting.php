<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * 系統設定(key-value)。透過 get/set 存取,讀取走快取(設定極少變動)。
 */
class SystemSetting extends Model
{
    protected $fillable = ['key', 'value'];

    private const CACHE_KEY = 'system_settings:all';

    /** 取單一設定值(字串),無則回 default。 */
    public static function get(string $key, ?string $default = null): ?string
    {
        return static::values()[$key] ?? $default;
    }

    /** 取布林開關(value === '1')。 */
    public static function getBool(string $key, bool $default = false): bool
    {
        $v = static::get($key);

        return $v === null ? $default : $v === '1';
    }

    /** @return array<string, string|null> 全部設定 key => value(快取)。注意:不可命名 all() — 會覆寫 Eloquent\Model::all()。 */
    public static function values(): array
    {
        return Cache::rememberForever(
            self::CACHE_KEY,
            fn () => static::query()->pluck('value', 'key')->all(),
        );
    }

    /** 寫入一筆設定並清快取。bool 以 '1'/'0' 存。 */
    public static function set(string $key, string|bool|null $value): void
    {
        $stored = is_bool($value) ? ($value ? '1' : '0') : $value;
        static::query()->updateOrCreate(['key' => $key], ['value' => $stored]);
        Cache::forget(self::CACHE_KEY);
    }
}
