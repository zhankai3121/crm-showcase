<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * readiness 檢查(部署關卡 CD-41)。/up 是 liveness(進程活著),這支證明「真的能服務請求」。
 *
 * 只證明進程活著的檢查擋不下「DB 密碼被覆蓋、但 app 活得很好」這類 502——
 * 藍綠切換要看的是這一支:失敗就不切流量。
 *
 * 刻意不掛任何中介層(見 bootstrap/app.php):web 群組會開 session,
 * 而 session driver 是 database——DB 掛掉時連 middleware 都跑不完,
 * 例外會在 controller 之外被拋出,結果回 500 而不是 503,失去「哪個相依壞了」的資訊。
 *
 * 回應刻意精簡:只給 fail 與失敗的 check 名稱,細節寫 log,不對外洩漏相依資訊。
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'db' => fn () => DB::select('select 1'),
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
