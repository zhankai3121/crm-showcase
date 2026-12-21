<?php

namespace App\Providers;

use App\Jobs\SendErrorReport;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // queue job 失敗(例如 async 功能的外部 API 掛掉)→ 回報 dbap 的統一報錯入口(D1)。
        // 報錯 job 自己失敗不回報,否則會自我迴圈。
        Queue::failing(function (JobFailed $event): void {
            $name = $event->job->resolveName();
            if ($name === SendErrorReport::class) {
                return;
            }
            SendErrorReport::dispatch('error', "queue job 失敗:{$name}", [
                'exception' => $event->exception::class,
                'message' => mb_substr($event->exception->getMessage(), 0, 500),
                'queue' => $event->job->getQueue(),
            ]);
        });
    }
}
