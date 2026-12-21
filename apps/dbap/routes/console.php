<?php

use App\Services\DiscordReporter;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 自動關帳(CONTRACTS §6.1):每日凌晨關掉到期訂閱本期帳。需 scheduler 在跑
// (dev:`php artisan schedule:work`;prod:cron 每分鐘呼叫 `schedule:run`)。
Schedule::command('billing:close-due')->dailyAt('00:30')->withoutOverlapping()
    ->onFailure(fn () => DiscordReporter::report('dbap', 'critical', '排程失敗:billing:close-due(今天的帳沒關)'));

// 催繳:關帳後每日掃描欠費訂閱,寬限到期升級停權(#4 dunning)。排在關帳之後。
Schedule::command('billing:dunning')->dailyAt('01:00')->withoutOverlapping()
    ->onFailure(fn () => DiscordReporter::report('dbap', 'critical', '排程失敗:billing:dunning(催繳沒跑)'));

// 異常偵測:每小時掃 usage 產出 high_error / spike 事件(#9)。
Schedule::command('anomaly:scan')->hourly()->withoutOverlapping()
    ->onFailure(fn () => DiscordReporter::report('dbap', 'error', '排程失敗:anomaly:scan'));

// 每日不變量掃描(06-資料庫 C2.3):資料本身 + 約束是否仍然有效。
// 排在關帳與催繳之後,才掃得到當天新產生的帳單。
Schedule::command('db:invariants --quiet-ok')->dailyAt('02:00')->withoutOverlapping();

// 排程器心跳(D1):排程器靜默死掉 = 不關帳、不催繳、不掃異常,而且沒有任何東西會叫。
// 每 5 分鐘打一次外部心跳服務(healthchecks.io 之類,SCHEDULER_HEARTBEAT_URL);
// 超過時間沒收到,由那一端發告警。沒設 URL 就不打。
Schedule::call(function (): void {
    $url = (string) config('services.heartbeat.scheduler_url');
    if ($url === '') {
        return;
    }
    try {
        Http::timeout(10)->get($url);
    } catch (Throwable $e) {
        Log::warning('排程器心跳送不出去', ['error' => $e->getMessage()]);
    }
})->everyFiveMinutes()->name('scheduler-heartbeat');
