<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * readiness 檢查(部署關卡 CD-41)。/up 是 liveness(進程活著),這支證明「真的能服務請求」。
 *
 * api 刻意不連業務 DB,所以相依只有 Redis(cache / 計量)與 queue。
 * dbap 的可達性刻意不納入:dbap 短暫不可用時 api 仍能靠 Redis 快照服務,
 * 把它算進來會讓 dbap 一抖動就整排 api 被踢出流量(串聯故障)。
 *
 * 不掛任何中介層——理由同 dbap 版本。
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'cache' => fn () => Cache::store()->put('_healthcheck', 1, 5),
            'queue' => fn () => Queue::size(),
        ];

        foreach ($checks as $name => $check) {
            try {
                $check();
            } catch (\Throwable $e) {
                Log::error('health check failed', ['check' => $name, 'error' => $e->getMessage()]);

                return response()->json(['status' => 'fail', 'check' => $name], 503);
            }
        }

        return response()->json(['status' => 'ok']);
    }
}
