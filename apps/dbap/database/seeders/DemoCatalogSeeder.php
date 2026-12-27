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
 * 展示用訂閱服務目錄與示範帳號 Seeder(冪等,可重複執行,不影響既有管理員帳號)。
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
            'relations.view',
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
                'status' => 'active',
                'description' => '即時中英日韓文件與對話翻譯 API,依處理字數計量。',
            ],
            [
                'code' => 'voice_stt',
                'name' => '語音轉逐字稿',
                'unit' => 'minutes',
                'mode' => 'async',
                'status' => 'active',
                'description' => '會議錄音與客服音檔轉文字並產出摘要,依音檔分鐘數計量。',
            ],
            [
                'code' => 'doc_ocr',
                'name' => '發票與文件辨識 (OCR)',
                'unit' => 'requests',
                'mode' => 'sync',
                'status' => 'active',
                'description' => '掃描 PDF、發票與表單自動抽取結構化欄位,依呼叫次數計量。',
            ],
            [
                'code' => 'ai_assistant',
                'name' => '企業知識庫問答',
                'unit' => 'requests',
                'mode' => 'sync',
                'status' => 'active',
                'description' => '串接企業文件 RAG 檢索與精準回覆,依問答次數計量。',
            ],
            [
                'code' => 'contract_audit',
                'name' => '合約條款風險審閱',
                'unit' => 'requests',
                'mode' => 'async',
                'status' => 'beta',
                'description' => '自動標註商務合約高風險條款與修訂建議(商務旗艦版以上限定)。',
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
                    'status' => $def['status'],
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
                'description' => '適合中小企業與產品團隊,解鎖 4 項主力 AI 服務並支援彈性超量計費,高併發不中斷。',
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
                'description' => '適合高用量營運團隊,全數 5 項服務(含合約條款審閱)與更高併發限流、更低超量單價。',
                'price_monthly' => '3990.00',
                'currency' => 'TWD',
                'is_public' => true,
                'quotas' => [
                    'ai_translate' => ['included_quota' => 1500000, 'overage_unit_price' => '3.000000', 'overage_block_size' => 10000, 'overage_cap' => null, 'rate_limit_per_min' => 300],
                    'voice_stt' => ['included_quota' => 600, 'overage_unit_price' => '2.000000', 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 60],
                    'doc_ocr' => ['included_quota' => 8000, 'overage_unit_price' => '0.600000', 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 180],
                    'ai_assistant' => ['included_quota' => 10000, 'overage_unit_price' => '0.300000', 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 180],
                    'contract_audit' => ['included_quota' => 300, 'overage_unit_price' => '12.000000', 'overage_block_size' => 1, 'overage_cap' => 2000, 'rate_limit_per_min' => 30],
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
                    'contract_audit' => ['included_quota' => null, 'overage_unit_price' => null, 'overage_block_size' => 1, 'overage_cap' => null, 'rate_limit_per_min' => 120],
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

        // 1) 主力展示帳號:專業成長版(期中第 15 天,含超量用量、綁定卡片、已付發票、2 把金鑰)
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

        ApiKey::firstOrCreate(
            ['key_hash' => hash('sha256', 'sk_live_demo_showcase_pro_key_0002')],
            [
                'member_id' => $proMember->id,
                'subscription_id' => $proSub->id,
                'name' => 'Staging 測試金鑰',
                'key_prefix' => 'sk_live_stg1',
                'status' => 'active',
                'expires_at' => $now->copy()->addDays(45),
                'last_used_at' => $now->copy()->subDays(1),
            ],
        );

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

        // 2) 催繳補繳展示帳號:入門體驗版 past_due + 1 張未付 issued 帳單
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

        ApiKey::firstOrCreate(
            ['key_hash' => hash('sha256', 'sk_live_demo_showcase_od_key_0001')],
            [
                'member_id' => $overdueMember->id,
                'subscription_id' => $odSub->id,
                'name' => '個人工具金鑰',
                'key_prefix' => 'sk_live_od01',
                'status' => 'active',
                'last_used_at' => $now->copy()->subDays(3),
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

        // 3) 商務旗艦版活躍客戶:極光數位顧問(含 active + revoked 兩把金鑰、合約審閱用量)
        $bizMember = Member::updateOrCreate(
            ['email' => 'alice@aurora-tech.tw'],
            [
                'name' => '蘇怡婷',
                'email_verified_at' => $now,
                'password' => 'Demo1234!',
                'must_change_password' => false,
                'company' => '極光數位顧問有限公司',
                'status' => 'active',
                'invoice_type' => 'b2b',
                'tax_id' => '53129840',
                'carrier_type' => 'none',
                'carrier_code' => null,
                'tags' => ['business', 'b2b'],
            ],
        );

        $bizStart = $now->copy()->subDays(10)->startOfHour();
        $bizSub = Subscription::firstOrCreate(
            ['member_id' => $bizMember->id, 'gateway_subscription_ref' => 'MOCKSUB_DEMO_BIZ_01'],
            [
                'plan_id' => $plans['business_monthly']->id,
                'status' => 'active',
                'gateway' => 'mock',
                'card_brand' => 'Visa',
                'card_last4' => '8812',
                'card_exp' => '05/2029',
                'current_period_start' => $bizStart,
                'current_period_end' => $bizStart->copy()->addMonth(),
            ],
        );

        $bizKey = ApiKey::firstOrCreate(
            ['key_hash' => hash('sha256', 'sk_live_demo_aurora_erp_0001')],
            [
                'member_id' => $bizMember->id,
                'subscription_id' => $bizSub->id,
                'name' => 'ERP 串接主金鑰',
                'key_prefix' => 'sk_live_aur1',
                'status' => 'active',
                'last_used_at' => $now->copy()->subMinutes(25),
            ],
        );

        ApiKey::firstOrCreate(
            ['key_hash' => hash('sha256', 'sk_live_demo_aurora_old_0002')],
            [
                'member_id' => $bizMember->id,
                'subscription_id' => $bizSub->id,
                'name' => '舊版整合金鑰(已輪換)',
                'key_prefix' => 'sk_live_aur0',
                'status' => 'revoked',
                'last_used_at' => $now->copy()->subDays(20),
            ],
        );

        Invoice::firstOrCreate(
            ['subscription_id' => $bizSub->id, 'period_start' => $bizStart->copy()],
            [
                'period_end' => $bizSub->current_period_end->copy(),
                'flat_amount' => '3990.00',
                'overage_amount' => '0.00',
                'total_amount' => '3990.00',
                'currency' => 'TWD',
                'status' => 'paid',
                'gateway_invoice_ref' => 'MOCKTRD_BIZ_01',
                'einvoice_number' => 'MK88009012',
                'einvoice_status' => 'issued',
                'issued_at' => $bizStart->copy()->addMinutes(3),
            ],
        );

        UsageRecord::firstOrCreate(
            ['idempotency_key' => 'demo-biz-audit-1'],
            [
                'api_key_id' => $bizKey->id,
                'subscription_id' => $bizSub->id,
                'feature_id' => $features['contract_audit']->id,
                'units' => 118,
                'status' => 'success',
                'occurred_at' => $now->copy()->subHours(6),
            ],
        );

        // 4) 企業專約版客戶:福爾摩沙物流(manual 合約結算,2 把產線金鑰)
        $entMember = Member::updateOrCreate(
            ['email' => 'kevin@formosa-logistics.tw'],
            [
                'name' => '張志豪',
                'email_verified_at' => $now,
                'password' => 'Demo1234!',
                'must_change_password' => false,
                'company' => '福爾摩沙物流股份有限公司',
                'status' => 'active',
                'invoice_type' => 'b2b',
                'tax_id' => '80452179',
                'carrier_type' => 'none',
                'carrier_code' => null,
                'tags' => ['enterprise', 'vip'],
            ],
        );

        $entStart = $now->copy()->subDays(8)->startOfHour();
        $entSub = Subscription::firstOrCreate(
            ['member_id' => $entMember->id, 'gateway_subscription_ref' => 'CONTRACT_FORMOSA_2026'],
            [
                'plan_id' => $plans['enterprise_custom']->id,
                'status' => 'active',
                'gateway' => 'manual',
                'current_period_start' => $entStart,
                'current_period_end' => $entStart->copy()->addMonth(),
            ],
        );

        $entKey = ApiKey::firstOrCreate(
            ['key_hash' => hash('sha256', 'sk_live_demo_formosa_ocr_0001')],
            [
                'member_id' => $entMember->id,
                'subscription_id' => $entSub->id,
                'name' => '倉儲 OCR 產線',
                'key_prefix' => 'sk_live_fms1',
                'status' => 'active',
                'last_used_at' => $now->copy()->subMinutes(5),
            ],
        );

        ApiKey::firstOrCreate(
            ['key_hash' => hash('sha256', 'sk_live_demo_formosa_rag_0002')],
            [
                'member_id' => $entMember->id,
                'subscription_id' => $entSub->id,
                'name' => '客服知識庫 Bot',
                'key_prefix' => 'sk_live_fms2',
                'status' => 'active',
                'last_used_at' => $now->copy()->subMinutes(18),
            ],
        );

        Invoice::firstOrCreate(
            ['subscription_id' => $entSub->id, 'period_start' => $entStart->copy()],
            [
                'period_end' => $entSub->current_period_end->copy(),
                'flat_amount' => '12000.00',
                'overage_amount' => '0.00',
                'total_amount' => '12000.00',
                'currency' => 'TWD',
                'status' => 'paid',
                'einvoice_number' => 'MK88009901',
                'einvoice_status' => 'issued',
                'issued_at' => $entStart->copy()->addHours(1),
            ],
        );

        UsageRecord::firstOrCreate(
            ['idempotency_key' => 'demo-ent-ocr-1'],
            [
                'api_key_id' => $entKey->id,
                'subscription_id' => $entSub->id,
                'feature_id' => $features['doc_ocr']->id,
                'units' => 14200,
                'status' => 'success',
                'occurred_at' => $now->copy()->subHours(1),
            ],
        );

        // 5) 入門體驗版活躍客戶:海港設計工作室
        $starterMember = Member::updateOrCreate(
            ['email' => 'mei@studio-harbor.tw'],
            [
                'name' => '許雅筑',
                'email_verified_at' => $now,
                'password' => 'Demo1234!',
                'must_change_password' => false,
                'company' => '海港設計工作室',
                'status' => 'active',
                'invoice_type' => 'b2b',
                'tax_id' => '91203455',
                'carrier_type' => 'none',
                'carrier_code' => null,
                'tags' => ['starter'],
            ],
        );

        $stStart = $now->copy()->subDays(12)->startOfHour();
        $stSub = Subscription::firstOrCreate(
            ['member_id' => $starterMember->id, 'gateway_subscription_ref' => 'MOCKSUB_DEMO_HARBOR'],
            [
                'plan_id' => $plans['starter_monthly']->id,
                'status' => 'active',
                'gateway' => 'mock',
                'card_brand' => 'JCB',
                'card_last4' => '3528',
                'card_exp' => '11/2028',
                'current_period_start' => $stStart,
                'current_period_end' => $stStart->copy()->addMonth(),
            ],
        );

        ApiKey::firstOrCreate(
            ['key_hash' => hash('sha256', 'sk_live_demo_harbor_key_0001')],
            [
                'member_id' => $starterMember->id,
                'subscription_id' => $stSub->id,
                'name' => '官網多語翻譯',
                'key_prefix' => 'sk_live_hbr1',
                'status' => 'active',
                'last_used_at' => $now->copy()->subHours(9),
            ],
        );

        // 6) 試用中客戶(trialing):頂點聯合法律事務所(商務旗艦版)
        $trialMember = Member::updateOrCreate(
            ['email' => 'jason@vertex-law.tw'],
            [
                'name' => '鄭宇軒',
                'email_verified_at' => $now,
                'password' => 'Demo1234!',
                'must_change_password' => false,
                'company' => '頂點聯合法律事務所',
                'status' => 'active',
                'invoice_type' => 'b2b',
                'tax_id' => '42881023',
                'carrier_type' => 'none',
                'carrier_code' => null,
                'tags' => ['trial', 'legal'],
            ],
        );

        $trStart = $now->copy()->subDays(3)->startOfHour();
        $trSub = Subscription::firstOrCreate(
            ['member_id' => $trialMember->id, 'gateway_subscription_ref' => 'TRIAL_VERTEX_01'],
            [
                'plan_id' => $plans['business_monthly']->id,
                'status' => 'trialing',
                'gateway' => 'manual',
                'current_period_start' => $trStart,
                'current_period_end' => $trStart->copy()->addDays(14),
            ],
        );

        ApiKey::firstOrCreate(
            ['key_hash' => hash('sha256', 'sk_live_demo_vertex_poc_0001')],
            [
                'member_id' => $trialMember->id,
                'subscription_id' => $trSub->id,
                'name' => '合約審閱 POC',
                'key_prefix' => 'sk_live_vtx1',
                'status' => 'active',
                'expires_at' => $now->copy()->addDays(11),
                'last_used_at' => $now->copy()->subHours(4),
            ],
        );

        // 7) 已暫停客戶(suspended):北歐選物電商(專業成長版)
        $suspMember = Member::updateOrCreate(
            ['email' => 'lily@nordic-retail.tw'],
            [
                'name' => '吳佩珊',
                'email_verified_at' => $now,
                'password' => 'Demo1234!',
                'must_change_password' => false,
                'company' => '北歐選物電商有限公司',
                'status' => 'active',
                'invoice_type' => 'b2b',
                'tax_id' => '66712098',
                'carrier_type' => 'none',
                'carrier_code' => null,
                'tags' => ['suspended'],
            ],
        );

        $spStart = $now->copy()->subDays(22)->startOfHour();
        $spSub = Subscription::firstOrCreate(
            ['member_id' => $suspMember->id, 'gateway_subscription_ref' => 'MOCKSUB_DEMO_NORDIC'],
            [
                'plan_id' => $plans['pro_monthly']->id,
                'status' => 'suspended',
                'gateway' => 'mock',
                'current_period_start' => $spStart,
                'current_period_end' => $spStart->copy()->addMonth(),
            ],
        );

        ApiKey::firstOrCreate(
            ['key_hash' => hash('sha256', 'sk_live_demo_nordic_key_0001')],
            [
                'member_id' => $suspMember->id,
                'subscription_id' => $spSub->id,
                'name' => '電商客服翻譯(停用)',
                'key_prefix' => 'sk_live_nrd0',
                'status' => 'revoked',
                'last_used_at' => $now->copy()->subDays(12),
            ],
        );

        // 8) 尚未訂閱的潛在客戶(lead):方便現場展示「新增訂閱精靈」
        Member::updateOrCreate(
            ['email' => 'lead@future-ai.tw'],
            [
                'name' => '黃冠宇(潛在客戶)',
                'email_verified_at' => $now,
                'password' => 'Demo1234!',
                'must_change_password' => false,
                'company' => '未來智算股份有限公司',
                'status' => 'lead',
                'invoice_type' => 'b2b',
                'tax_id' => '90314582',
                'carrier_type' => 'none',
                'carrier_code' => null,
                'tags' => ['lead'],
            ],
        );
    }
}
