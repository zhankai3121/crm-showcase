<?php

namespace App\Console\Commands;

use App\Services\AnomalyDetector;
use Illuminate\Console\Command;

/**
 * 異常偵測掃描(#9)。dbap scheduler 每小時跑;也可手動執行。
 * 產出 high_error / spike 異常事件(去重),儀表板讀取顯示。
 */
class ScanAnomalies extends Command
{
    protected $signature = 'anomaly:scan';

    protected $description = 'Scan usage for anomalies (high_error, spike) and record anomaly_events (#9)';

    public function handle(AnomalyDetector $detector): int
    {
        $count = $detector->scan();
        $this->info("異常掃描完成:新開 {$count} 筆事件。");

        return self::SUCCESS;
    }
}
