<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 用量批次回報到 dbap(CONTRACTS §2.2):每分鐘 flush 待回報佇列。
Schedule::command('usage:flush')->everyMinute()->withoutOverlapping();
