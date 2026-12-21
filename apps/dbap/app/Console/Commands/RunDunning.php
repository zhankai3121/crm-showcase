<?php

namespace App\Console\Commands;

use App\Services\BillingService;
use Illuminate\Console\Command;

/**
 * 催繳掃描(dunning)。dbap scheduler 每日跑;也可手動執行。
 * 有未付帳單或已標記欠費的訂閱:寬限到期升級停權、付清復權(見 BillingService::evaluateDunning)。
 */
class RunDunning extends Command
{
    protected $signature = 'billing:dunning';

    protected $description = 'Escalate delinquent subscriptions (past_due -> suspended after grace) and restore paid-up ones';

    public function handle(BillingService $billing): int
    {
        $count = $billing->runDunning();
        $this->info("催繳掃描完成:評估 {$count} 筆訂閱。");

        return self::SUCCESS;
    }
}
