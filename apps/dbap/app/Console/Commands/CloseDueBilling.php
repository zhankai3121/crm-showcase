<?php

namespace App\Console\Commands;

use App\Services\BillingService;
use Illuminate\Console\Command;

/**
 * 自動關帳(CONTRACTS §6.1)。dbap scheduler 每日跑;也可手動執行。
 * 撈 current_period_end <= now 且 status ∈ (active, past_due) 的訂閱逐筆關帳。
 */
class CloseDueBilling extends Command
{
    protected $signature = 'billing:close-due';

    protected $description = 'Close billing for subscriptions whose current period has ended (CONTRACTS §6.1)';

    public function handle(BillingService $billing): int
    {
        $count = $billing->closeDue();
        $this->info("關帳完成:開出 {$count} 張 invoice。");

        return self::SUCCESS;
    }
}
