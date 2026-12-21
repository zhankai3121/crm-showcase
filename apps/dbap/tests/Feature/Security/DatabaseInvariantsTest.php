<?php

namespace Tests\Feature\Security;

use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\UsageRecord;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 資料庫層的不變量(06-資料庫 C2.2)。
 *
 * 這些測試刻意「繞過應用層」直接寫資料庫——要驗的正是「應用層被繞過時還擋不擋得住」。
 * 只在應用層檢查的規則,新的寫入點(排程、修資料的腳本)不會自動繼承。
 */
class DatabaseInvariantsTest extends TestCase
{
    public function test_帳單金額不可為負(): void
    {
        $this->expectException(QueryException::class);

        Invoice::factory()->create(['flat_amount' => -1, 'total_amount' => -1]);
    }

    public function test_帳單總額必須等於月費加超量(): void
    {
        $this->expectException(QueryException::class);

        Invoice::factory()->create(['flat_amount' => 100, 'overage_amount' => 5, 'total_amount' => 999]);
    }

    public function test_帳單期間不可顛倒(): void
    {
        $this->expectException(QueryException::class);

        Invoice::factory()->create([
            'period_start' => now(),
            'period_end' => now()->subDay(),
        ]);
    }

    public function test_方案月費不可為負(): void
    {
        $this->expectException(QueryException::class);

        Plan::factory()->create(['price_monthly' => -1]);
    }

    public function test_訂閱期間不可顛倒(): void
    {
        $this->expectException(QueryException::class);

        Subscription::factory()->create([
            'current_period_start' => now(),
            'current_period_end' => now()->subDay(),
        ]);
    }

    public function test_稽核紀錄不可被修改(): void
    {
        $agent = $this->actingAsAgent();
        AuditLogger::record('test.action', $agent, ['a' => 1]);
        $id = DB::table('audit_logs')->value('id');

        $this->expectException(QueryException::class);
        DB::table('audit_logs')->where('id', $id)->update(['action' => 'tampered']);
    }

    public function test_稽核紀錄不可被刪除(): void
    {
        $agent = $this->actingAsAgent();
        AuditLogger::record('test.action', $agent, ['a' => 1]);

        $this->expectException(QueryException::class);
        DB::table('audit_logs')->delete();
    }

    public function test_用量紀錄的冪等鍵唯一(): void
    {
        $record = UsageRecord::factory()->create(['idempotency_key' => 'dup-key-1']);

        $this->expectException(QueryException::class);
        UsageRecord::factory()->create([
            'api_key_id' => $record->api_key_id,
            'subscription_id' => $record->subscription_id,
            'feature_id' => $record->feature_id,
            'idempotency_key' => 'dup-key-1',
        ]);
    }

    public function test_同一訂閱同期只能有一張帳單(): void
    {
        $invoice = Invoice::factory()->create();

        $this->expectException(QueryException::class);
        Invoice::factory()->create([
            'subscription_id' => $invoice->subscription_id,
            'period_start' => $invoice->period_start,
        ]);
    }

    public function test_不變量掃描在乾淨資料上通過(): void
    {
        $this->assertSame(0, Artisan::call('db:invariants'));
    }

    public function test_不變量掃描抓得到壞資料(): void
    {
        // 暫時停用 CHECK,塞一筆壞帳單 → 掃描必須叫(否則這份掃描只是心理安慰)
        DB::statement('ALTER TABLE invoices ALTER CHECK ck_invoices_total_sum NOT ENFORCED');
        try {
            Invoice::factory()->create(['flat_amount' => 10, 'overage_amount' => 5, 'total_amount' => 999]);

            // 用 Artisan::call() 而不是 $this->artisan():PendingCommand 是在物件解構時
            // 才真的跑,存進變數會拖到方法結束(也就是 finally 清完資料之後)才執行。
            $this->assertNotSame(0, Artisan::call('db:invariants'));
        } finally {
            DB::table('invoices')->delete();
            DB::statement('ALTER TABLE invoices ALTER CHECK ck_invoices_total_sum ENFORCED');
        }
    }
}
