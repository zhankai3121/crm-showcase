<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * 分頁上限(04-後端 C4.1 / BE-41)。
 *
 * 沒有上限的端點就是沒有上限的爆炸半徑:`?per_page=999999` 一次把整表撈走,
 * 既是效能地雷,也是內部資料外流最省事的路徑。
 */
final class Pagination
{
    public const MAX = 100;

    public static function perPage(Request $request, int $default = 20): int
    {
        $value = $request->integer('per_page', $default);

        return max(1, min($value, self::MAX));
    }
}
