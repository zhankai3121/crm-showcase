<?php

namespace App\Console\Commands;

use App\Services\UsageReporter;
use Illuminate\Console\Command;

/**
 * 批次把待回報用量 flush 到 dbap(CONTRACTS §2.2)。排程每分鐘跑(見 routes/console.php)。
 */
class FlushUsage extends Command
{
    protected $signature = 'usage:flush';

    protected $description = 'Flush pending usage records to dbap (CONTRACTS §2.2)';

    public function handle(UsageReporter $reporter): int
    {
        $sent = $reporter->flush();
        $this->info("已回報 {$sent} 筆用量。");

        return self::SUCCESS;
    }
}
