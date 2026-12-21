<?php

namespace App\Console\Commands;

use App\Services\DiscordReporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 每日不變量掃描(06-資料庫 C2.3)。
 *
 * 這份掃描的價值不在「發現問題」,而在**證明約束仍然有效**——約束會因為一次遷移被移除、
 * 一個 trigger 被覆蓋、一張新表沒套上規則而悄悄消失。所以除了掃資料,也直接檢查
 * 「約束本身還在不在」,並實際嘗試一次違規寫入,確認它真的會叫(否則長年全 0 的掃描
 * 只是心理安慰)。
 *
 * 任一項非 0 → 記錄 + 推報錯 webhook + 非 0 離開碼。
 */
class ScanInvariants extends Command
{
    protected $signature = 'db:invariants {--quiet-ok : 一切正常時不輸出}';

    protected $description = '每日資料不變量掃描:資料本身 + 約束是否仍然有效(C2.3)';

    /** @var array<string, string> 名稱 => 應該回 0 筆的查詢 */
    private const DATA_CHECKS = [
        '帳單金額為負' => 'SELECT count(*) FROM invoices WHERE flat_amount < 0 OR overage_amount < 0 OR total_amount < 0',
        '帳單總額 ≠ 月費 + 超量' => 'SELECT count(*) FROM invoices WHERE total_amount <> flat_amount + overage_amount',
        '帳單期間顛倒' => 'SELECT count(*) FROM invoices WHERE period_end <= period_start',
        '訂閱期間顛倒' => 'SELECT count(*) FROM subscriptions WHERE current_period_end <= current_period_start',
        '方案月費為負' => 'SELECT count(*) FROM plans WHERE price_monthly < 0',
        '超量單價為負' => 'SELECT count(*) FROM plan_feature_quotas WHERE overage_unit_price < 0',
        // 孤兒:外鍵理論上擋得住,掃它是為了證明外鍵還在
        '用量紀錄找不到訂閱' => 'SELECT count(*) FROM usage_records u LEFT JOIN subscriptions s ON s.id = u.subscription_id WHERE s.id IS NULL',
        '金鑰找不到會員' => 'SELECT count(*) FROM api_keys k LEFT JOIN members m ON m.id = k.member_id WHERE m.id IS NULL',
        // 業務一致性:同一個會員不該同時有兩筆生效訂閱
        '同一會員多筆生效訂閱' => 'SELECT count(*) FROM (SELECT member_id FROM subscriptions WHERE status = "active" GROUP BY member_id HAVING count(*) > 1) x',
    ];

    /** @var list<string> 應該存在的 CHECK 約束 */
    private const REQUIRED_CHECKS = [
        'ck_invoices_amounts_nonneg',
        'ck_invoices_total_sum',
        'ck_invoices_period_order',
        'ck_plans_price_nonneg',
        'ck_quota_price_nonneg',
        'ck_subscriptions_period_order',
    ];

    /** @var list<string> 應該存在的 trigger */
    private const REQUIRED_TRIGGERS = [
        'trg_audit_logs_no_update',
        'trg_audit_logs_no_delete',
    ];

    public function handle(): int
    {
        $problems = [];

        foreach (self::DATA_CHECKS as $name => $sql) {
            // sql-ok: $sql 全部來自本檔的 DATA_CHECKS 常數,沒有任何請求輸入
            $count = (int) DB::selectOne("SELECT ({$sql}) AS c")->c;
            if ($count > 0) {
                $problems[] = "{$name}:{$count} 筆";
            }
            if (! $this->option('quiet-ok')) {
                $this->line(sprintf('  %-24s %d', $name, $count));
            }
        }

        // 約束本身還在嗎
        // information_schema 的欄位名在 MySQL 8 是大寫,取別名才拿得到。
        $existingChecks = collect(DB::select(
            'SELECT CONSTRAINT_NAME AS name FROM information_schema.table_constraints
             WHERE CONSTRAINT_SCHEMA = ? AND CONSTRAINT_TYPE = "CHECK"',
            [DB::getDatabaseName()],
        ))->map(fn ($row) => (string) $row->name)->all();
        foreach (self::REQUIRED_CHECKS as $check) {
            if (! in_array($check, $existingChecks, true)) {
                $problems[] = "CHECK 約束不見了:{$check}";
            }
        }

        $existingTriggers = collect(DB::select(
            'SELECT TRIGGER_NAME AS name FROM information_schema.triggers WHERE TRIGGER_SCHEMA = ?',
            [DB::getDatabaseName()],
        ))->map(fn ($row) => (string) $row->name)->all();
        // 應用帳號沒有 TRIGGER 權限時,information_schema.triggers 會是空的——那不是
        // 「trigger 不見了」,而是「看不到」。這種情況以下面的實測為準。
        if ($existingTriggers === []) {
            if (! $this->option('quiet-ok')) {
                $this->line('  (本帳號無 TRIGGER 權限,無法列出 trigger → 以實際嘗試寫入的結果為準)');
            }
        } else {
            foreach (self::REQUIRED_TRIGGERS as $trigger) {
                if (! in_array($trigger, $existingTriggers, true)) {
                    $problems[] = "trigger 不見了:{$trigger}";
                }
            }
        }

        // 備份用 mysqldump 不帶 --events(那需要過大的 EVENT 權限)。所以一旦有人開始用
        // MySQL EVENT,備份就會漏掉它——在這裡盯著。
        $events = (int) DB::selectOne(
            'SELECT count(*) AS c FROM information_schema.events WHERE EVENT_SCHEMA = ?',
            [DB::getDatabaseName()],
        )->c;
        if ($events > 0) {
            $problems[] = "資料庫有 {$events} 個 MySQL EVENT,但備份沒有匯出 events(見 bin/backup-db.sh)";
        }

        // 實際戳一下:稽核表真的改不動嗎(權限或 trigger 任一道有效即可)
        if (! $this->auditIsAppendOnly()) {
            $problems[] = 'audit_logs 竟然可以被 UPDATE(權限與 trigger 兩道都失效)';
        }

        if ($problems !== []) {
            $this->error('不變量掃描發現問題:');
            foreach ($problems as $p) {
                $this->line("  ✗ {$p}");
            }
            DiscordReporter::report('dbap', 'error', '每日不變量掃描失敗', ['problems' => $problems]);

            return self::FAILURE;
        }

        if (! $this->option('quiet-ok')) {
            $this->info('不變量掃描通過:資料乾淨,CHECK 約束都在,稽核表實測改不動。');
        }

        return self::SUCCESS;
    }

    /** 在交易內故意違規一次,能被擋下才算通過(擋下後 rollback,不留痕跡)。 */
    private function auditIsAppendOnly(): bool
    {
        if (DB::table('audit_logs')->doesntExist()) {
            return true;   // 沒有資料可戳,交給上面的 trigger 存在性檢查
        }

        try {
            DB::beginTransaction();
            DB::table('audit_logs')->limit(1)->update(['action' => '__invariant_probe__']);
            DB::rollBack();

            return false;   // 竟然成功了
        } catch (Throwable) {
            DB::rollBack();

            return true;
        }
    }
}
