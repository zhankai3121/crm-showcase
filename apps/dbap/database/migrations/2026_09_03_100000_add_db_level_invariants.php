<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 把不變量下沉到資料庫(06-資料庫 C2.2)。
 *
 * 只寫在應用層的規則,「寫對了就安全,寫錯了就出事」——而且新的寫入點(排程、修資料的
 * 臨時腳本、未來的金流回呼)不會自動繼承那些規則。寫進 DB 之後,規則就不再依賴
 * 「有沒有人記得遵守規則」。
 *
 * 本檔加三類:
 *   1. 金額 CHECK(DECIMAL 是有號的,型別本身擋不住負數)
 *   2. 期間 CHECK(end > start,擋出「負長度」的計費期間)
 *   3. audit_logs append-only trigger(權限之外的第二道:入侵者拿到應用帳號也抹不掉足跡)
 */
return new class extends Migration
{
    /** @var array<string, string> 約束名稱 => 定義 */
    private const CHECKS = [
        // 金額不可為負(退款/折讓要用其他欄位或紅字單表達,不是把金額寫成負數)
        'ck_invoices_amounts_nonneg' => 'ALTER TABLE invoices ADD CONSTRAINT ck_invoices_amounts_nonneg CHECK (flat_amount >= 0 AND overage_amount >= 0 AND total_amount >= 0)',
        // 帳單總額必須等於「月費 + 超量」,對帳才有意義
        'ck_invoices_total_sum' => 'ALTER TABLE invoices ADD CONSTRAINT ck_invoices_total_sum CHECK (total_amount = flat_amount + overage_amount)',
        'ck_invoices_period_order' => 'ALTER TABLE invoices ADD CONSTRAINT ck_invoices_period_order CHECK (period_end > period_start)',
        'ck_plans_price_nonneg' => 'ALTER TABLE plans ADD CONSTRAINT ck_plans_price_nonneg CHECK (price_monthly >= 0)',
        'ck_quota_price_nonneg' => 'ALTER TABLE plan_feature_quotas ADD CONSTRAINT ck_quota_price_nonneg CHECK (overage_unit_price IS NULL OR overage_unit_price >= 0)',
        'ck_subscriptions_period_order' => 'ALTER TABLE subscriptions ADD CONSTRAINT ck_subscriptions_period_order CHECK (current_period_end > current_period_start)',
    ];

    public function up(): void
    {
        foreach (self::CHECKS as $sql) {
            DB::statement($sql);
        }

        // audit_logs 只增不改不刪。SIGNAL 讓違規的寫入直接失敗(而不是靜默成功)。
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_audit_logs_no_update BEFORE UPDATE ON audit_logs
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only'
        SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_audit_logs_no_delete BEFORE DELETE ON audit_logs
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only'
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_audit_logs_no_delete');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_audit_logs_no_update');

        foreach (array_keys(self::CHECKS) as $name) {
            $table = explode(' ', str_replace('ALTER TABLE ', '', self::CHECKS[$name]))[0];
            DB::statement("ALTER TABLE {$table} DROP CHECK {$name}");
        }
    }
};
