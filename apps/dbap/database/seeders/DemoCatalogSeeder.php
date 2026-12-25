<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\ApiKey;
use App\Models\Feature;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\UsageRecord;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;

/**
 * 展示用訂閱服務目錄與示範帳號 Seeder(冪等,可重複執行,不影響既有資料)。
 *
 * 刻意獨立於 DatabaseSeeder(CONTRACTS §5:預設 seed 只種平台外殼)。
 * 執行方式:docker compose exec dbap php artisan db:seed --class=DemoCatalogSeeder
 */
class DemoCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $features = $this->seedFeatures();
        $plans = $this->seedPlans($features);
        $this->seedShowcaseMembers($plans, $features);
        $this->seedReadOnlyViewerAgent();
    }

    /** 建立給面試官 / 訪客體驗用的純唯讀管理員(僅 *.view 權限,無法異動任何資料)。 */
    private function seedReadOnlyViewerAgent(): void
    {
        $viewer = Agent::updateOrCreate(
            ['email' => 'viewer@showcase.test'],
            [
                'name' => '唯讀體驗帳號 (Viewer)',
                'password' => 'Viewer1234!',
                'must_change_credentials' => false,
                'status' => 'active',
            ],
        );

        $viewPerms = [
            'members.view',
            'plans.view',
            'features.view',
            'subscriptions.view',
            'apikeys.view',
            'invoices.view',
            'audit.view',
        ];
        foreach ($viewPerms as $perm) {
            Permission::findOrCreate($perm, 'web');
        }
        $viewer->syncRoles([]);
        $viewer->syncPermissions($viewPerms);
    }

    /** @return array<string, Feature> */
    private function seedFeatures(): array
    {
        $defs = [
            [
                'code' => 'ai_translate',
                'name' => 'AI 多語翻譯',
                'unit' => 'characters',
                'mode' => 'sync',
                'description' => '即時中英日韓文件與對話翻譯 API,依處理字數計量。',
            ],
            [
                'code' => 'voice_stt',
                'name' => '語音轉逐字稿',
                'unit' => 'minutes',
                'mode' => 'async',
                'description' => '會議錄音與客服音檔轉文字並產出摘要,依音檔分鐘數計量。',
            ],
            [
                'code' => 'doc_ocr',
                'name' => '發票與文件辨識 (OCR)',
                'unit' => 'requests',
                'mode' => 'sync',
                'description' => '掃描 PDF、發票與表單自動抽取結構化欄位,依呼叫次數計量。',
            ],
            [
                'code' => 'ai_assistant',
                'name' => '企業知識庫問答',
                'unit' => 'requests',
                'mode' => 'sync',
                'description' => '串接企業文件 RAG 檢索與精準回覆,依問答次數計量。',
            ],
        ];

        $result = [];
        foreach ($defs as $def) {
            $result[$def['code']] = Feature::updateOrCreate(
                ['code' => $def['code']],
                [
                    'name' => $def['name'],
                    'unit' => $def['unit'],
                    'mode' => $def['mode'],
                    'status' => 'active',
                    'manifest' => [
                        'source' => 'manual',
                        'version' => '1.0.0',
                        'description' => $def['description'],
                    ],
                ],
            );
        }

        return $result;
    }

    /**
     * @param  array<string, Feature>  $features
     * @return array<string, Plan>
     */
    private function seedPlans(array $features): array
    {
        $defs = [
            [
                'code' => 'starter_monthly',
                'name' => '入門體驗版',
                'description' => '適合個人開發者與小型專案起步,內含常用翻譯與文件辨識額度;達上限自動保護不超收。',
                'price_monthly' => '490.00',
                'currency' => 'TWD',
                'is_public' => true,
                'quotas' => [
                    'ai_translate' => ['included_quota' => 50000, 'overage_unit_price' => null, 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 30],
                    'doc_ocr' => ['included_quota' => 200, 'overage_unit_price' => null, 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 20],
                ],
            ],
            [
                'code' => 'pro_monthly',
                'name' => '專業成長版',
                'description' => '適合中小企業與產品團隊,完整解鎖 4 項 AI 服務並支援彈性超量計費,高併發不中斷。',
                'price_monthly' => '1490.00',
                'currency' => 'TWD',
                'is_public' => true,
                'quotas' => [
                    'ai_translate' => ['included_quota' => 300000, 'overage_unit_price' => '5.000000', 'overage_block_size' => 10000, 'overage_cap' => 1000000, 'rate_limit_per_min' => 120],
                    'voice_stt' => ['included_quota' => 120, 'overage_unit_price' => '3.000000', 'overage_block_size' => 1, 'overage_cap' => 600, 'rate_limit_per_min' => 30],
                    'doc_ocr' => ['included_quota' => 1500, 'overage_unit_price' => '1.000000', 'overage_block_size' => 1, 'overage_cap' => 5000, 'rate_limit_per_min' => 60],
                    'ai_assistant' => ['included_quota' => 2000, 'overage_unit_price' => '0.500000', 'overage_block_size' => 1, 'overage_cap' => 10000, 'rate_limit_per_min' => 60],
                ],
            ],
            [
                'code' => 'business_monthly',
                'name' => '商務旗艦版',
                'description' => '適合高用量營運團隊,大幅提升內含額度與速率限制,並享有更優惠的超量單價。',
                'price_monthly' => '3990.00',
                'currency' => 'TWD',
                'is_public' => true,
                'quotas' => [
                    'ai_translate' => ['included_quota' => 1500000, 'overage_unit_price' => '3.000000', 'overage_block_size' => 10000, 'overage_cap' => null, 'rate_limit_per_min' => 300],
                    'voice_stt' => ['included_quota' => 600, 'overage_unit_price' => '2.000000', 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 60],
                    'doc_ocr' => ['included_quota' => 8000, 'overage_unit_price' => '0.600000', 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 180],
                    'ai_assistant' => ['included_quota' => 10000, 'overage_unit_price' => '0.300000', 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 180],
                ],
            ],
            [
                'code' => 'enterprise_custom',
                'name' => '企業專約版',
                'description' => '大型企業客製專約(僅限管理員由後台指派,不對外開放自助訂閱)。',
                'price_monthly' => '12000.00',
                'currency' => 'TWD',
                'is_public' => false,
                'quotas' => [
                    'ai_translate' => ['included_quota' => null, 'overage_unit_price' => null, 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 600],
                    'voice_stt' => ['included_quota' => null, 'overage_unit_price' => null, 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 120],
                    'doc_ocr' => ['included_quota' => null, 'overage_unit_price' => null, 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 600],
                    'ai_assistant' => ['included_quota' => null, 'overage_unit_price' => null, 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 600],
                ],
            ],
        ];

        $result = [];
        foreach ($defs as $def) {
            $plan = Plan::updateOrCreate(
                ['code' => $def['code']],
                [
                    'name' => $def['name'],
                    'description' => $def['description'],
                    'price_monthly' => $def['price_monthly'],
                    'currency' => $def['currency'],
                    'status' => 'active',
                    'is_public' => $def['is_public'],
                ],
            );

            foreach ($def['quotas'] as $featureCode => $quotaAttrs) {
                $plan->planFeatureQuotas()->updateOrCreate(
                    ['feature_id' => $features[$featureCode]->id],
                    $quotaAttrs,
                );
            }

            $result[$def['code']] = $plan;
        }

        return $result;
    }

    /**
     * @param  array<string, Plan>  $plans
     * @param  array<string, Feature>  $features
     */
    private function seedShowcaseMembers(array $plans, array $features): void
    {
        $now = Carbon::now();

        // 1) 主力展示帳號:專業成長版(期中第 15 天,含超量用量、綁定卡片、已付上期與本期發票)
        $proMember = Member::updateOrCreate(
            ['email' => 'demo@showcase.test'],
            [
                'name' => '林展演(專業版示範)',
                'email_verified_at' => $now,
                'password' => 'Demo1234!',
                'must_change_password' => false,
                'company' => '星海雲端科技有限公司',
                'status' => 'active',
                'invoice_type' => 'b2b',
                'tax_id' => '24536806',
                'carrier_type' => 'none',
                'carrier_code' => null,
                'tags' => ['showcase', 'pro'],
            ],
        );

        $proStart = $now->copy()->subDays(15)->startOfHour();
        $proEnd = $proStart->copy()->addMonth();

        $proSub = Subscription::firstOrCreate(
            ['member_id' => $proMember->id, 'gateway_subscription_ref' => 'MOCKSUB_DEMO_PRO'],
            [
                'plan_id' => $plans['pro_monthly']->id,
                'status' => 'active',
                'gateway' => 'mock',
                'card_brand' => 'Visa',
                'card_last4' => '4242',
                'card_exp' => '12/2029',
                'current_period_start' => $proStart,
                'current_period_end' => $proEnd,
            ],
        );

        // 幫示範訂閱建立一把金鑰(供 usage_records 外鍵與展示用)
        $proKey = ApiKey::firstOrCreate(
            ['key_hash' => hash('sha256', 'sk_live_demo_showcase_pro_key_0001')],
            [
                'member_id' => $proMember->id,
                'subscription_id' => $proSub->id,
                'name' => 'Production API Key',
                'key_prefix' => 'sk_live_demo',
                'status' => 'active',
                'last_used_at' => $now->copy()->subHours(2),
            ],
        );

        // 上期已付帳單(含超量與假電子發票,後台可直接示範部分退款開折讓單 / 全額退款作廢發票)
        $prevStart = $proSub->current_period_start->copy()->subMonth();
        Invoice::firstOrCreate(
            ['subscription_id' => $proSub->id, 'period_start' => $prevStart],
            [
                'period_end' => $proSub->current_period_start->copy(),
                'flat_amount' => '1490.00',
                'overage_amount' => '85.00',
                'total_amount' => '1575.00',
                'currency' => 'TWD',
                'status' => 'paid',
                'gateway_invoice_ref' => 'MOCKTRD_DEMO_PREV_01',
                'einvoice_number' => 'MK88001234',
                'einvoice_status' => 'issued',
                'issued_at' => $prevStart->copy()->addMinutes(5),
            ],
        );

        // 本期已付首期月費帳單
        Invoice::firstOrCreate(
            ['subscription_id' => $proSub->id, 'period_start' => $proSub->current_period_start->copy()],
            [
                'period_end' => $proSub->current_period_end->copy(),
                'flat_amount' => '1490.00',
                'overage_amount' => '0.00',
                'total_amount' => '1490.00',
                'currency' => 'TWD',
                'status' => 'paid',
                'gateway_invoice_ref' => 'MOCKTRD_DEMO_CURR_01',
                'einvoice_number' => 'MK88005678',
                'einvoice_status' => 'issued',
                'issued_at' => $proSub->current_period_start->copy()->addMinutes(2),
            ],
        );

        // 本期用量紀錄(翻譯超量 45,000 字 = TWD 25;OCR 超量 120 次 = TWD 120 → 總預估超量 TWD 145)
        $usageSamples = [
            ['key' => 'demo-pro-translate-1', 'feature' => 'ai_translate', 'units' => 345000, 'days_ago' => 3],
            ['key' => 'demo-pro-stt-1', 'feature' => 'voice_stt', 'units' => 85, 'days_ago' => 2],
            ['key' => 'demo-pro-ocr-1', 'feature' => 'doc_ocr', 'units' => 1620, 'days_ago' => 1],
            ['key' => 'demo-pro-rag-1', 'feature' => 'ai_assistant', 'units' => 920, 'days_ago' => 1],
        ];
        foreach ($usageSamples as $sample) {
            UsageRecord::firstOrCreate(
                ['idempotency_key' => $sample['key']],
                [
                    'api_key_id' => $proKey->id,
                    'subscription_id' => $proSub->id,
                    'feature_id' => $features[$sample['feature']]->id,
                    'units' => $sample['units'],
                    'status' => 'success',
                    'occurred_at' => $now->copy()->subDays($sample['days_ago']),
                ],
            );
        }

        // 2) 催繳補繳展示帳號:past_due 狀態 + 1 張未付 issued 帳單(登入直接示範線上補繳 → 自動復權)
        $overdueMember = Member::updateOrCreate(
            ['email' => 'overdue@showcase.test'],
            [
                'name' => '陳待繳(補繳復權示範)',
                'email_verified_at' => $now,
                'password' => 'Demo1234!',
                'must_change_password' => false,
                'company' => null,
                'status' => 'active',
                'invoice_type' => 'b2c',
                'tax_id' => null,
                'carrier_type' => 'mobile',
                'carrier_code' => '/DEMO123',
                'tags' => ['showcase', 'past_due'],
            ],
        );

        $odStart = $now->copy()->subDays(5)->startOfHour();
        $odEnd = $odStart->copy()->addMonth();

        $odSub = Subscription::firstOrCreate(
            ['member_id' => $overdueMember->id, 'gateway_subscription_ref' => 'MOCKSUB_DEMO_OVERDUE'],
            [
                'plan_id' => $plans['starter_monthly']->id,
                'status' => 'past_due',
                'gateway' => 'mock',
                'card_brand' => 'Mastercard',
                'card_last4' => '5555',
                'card_exp' => '08/2028',
                'current_period_start' => $odStart,
                'current_period_end' => $odEnd,
                'delinquent_at' => $now->copy()->subDays(2),
            ],
        );

        Invoice::firstOrCreate(
            ['subscription_id' => $odSub->id, 'period_start' => $odSub->current_period_start->copy()],
            [
                'period_end' => $odSub->current_period_end->copy(),
                'flat_amount' => '490.00',
                'overage_amount' => '0.00',
                'total_amount' => '490.00',
                'currency' => 'TWD',
                'status' => 'issued',
                'issued_at' => $now->copy()->subDays(2),
            ],
        );
    }
}
