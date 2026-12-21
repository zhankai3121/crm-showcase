<?php

namespace App\Console\Commands;

use App\Models\Feature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 功能註冊同步(CONTRACTS §2.3)。
 * 從 api 拉 GET /internal/features/manifest,依 code upsert 進 features。
 * api 是功能定義來源;dbap 存下來、管理員在上面設計價/配額。
 *
 * 新增整合 = api 多一模組 + manifest 多一筆 → 跑本指令,dbap/front 不改碼。
 * api 尚未建好時會優雅失敗(不丟例外),方便 dbap 先單獨開發。
 */
class SyncFeatures extends Command
{
    protected $signature = 'features:sync';

    protected $description = 'Sync feature registry from api manifest (CONTRACTS §2.3)';

    public function handle(): int
    {
        $base = rtrim((string) config('services.internal.api_url'), '/');
        $token = (string) config('services.internal.token');

        if ($base === '') {
            $this->error('API_INTERNAL_URL 未設定;無法同步。');

            return self::FAILURE;
        }

        try {
            $response = Http::timeout(5)
                ->withHeaders(['X-Internal-Token' => $token])
                ->acceptJson()
                ->get($base.'/internal/features/manifest');
        } catch (Throwable $e) {
            $this->error("無法連到 api({$base}):{$e->getMessage()}");
            $this->line('api 模組可能尚未建好 — 之後再跑。');

            return self::FAILURE;
        }

        if (! $response->successful()) {
            $this->error("api 回 {$response->status()};同步中止。");

            return self::FAILURE;
        }

        $manifest = $response->json();
        if (! is_array($manifest)) {
            $this->error('manifest 格式非陣列;同步中止。');

            return self::FAILURE;
        }

        $synced = 0;
        $skipped = 0;

        foreach ($manifest as $item) {
            if (! $this->valid($item)) {
                $skipped++;
                $this->warn('跳過格式不符的項目:'.json_encode($item, JSON_UNESCAPED_UNICODE));

                continue;
            }

            // 依 code upsert。status 由管理員掌控:建立時走 DB 預設 active,更新時不覆寫。
            Feature::updateOrCreate(
                ['code' => $item['code']],
                [
                    'name' => $item['name'],
                    'unit' => $item['unit'],
                    'mode' => $item['mode'],
                    'manifest' => $item,
                ],
            );
            $synced++;
        }

        $this->info("功能同步完成:upsert {$synced} 筆,跳過 {$skipped} 筆。");

        return self::SUCCESS;
    }

    /** @param mixed $item */
    private function valid($item): bool
    {
        return is_array($item)
            && isset($item['code'], $item['name'], $item['unit'], $item['mode'])
            && in_array($item['unit'], ['characters', 'minutes', 'requests', 'one_time'], true)
            && in_array($item['mode'], ['sync', 'async'], true);
    }
}
