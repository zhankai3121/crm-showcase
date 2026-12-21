<?php

namespace Database\Seeders;

use App\Models\ApiKey;
use App\Models\Feature;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\EntitlementService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * 選用示範資料:一鍵把 demo echo 模組跑通(CONTRACTS §2)。預設 seed 不含這個。
 *
 *   docker compose exec dbap php artisan db:seed --class=DemoSeeder
 *
 * 建 echo feature + 方案 + 會員 + 訂閱 + API key,印出明文 key(只印這次)。
 * 然後:curl -X POST http://localhost:8001/v1/echo -H "Authorization: Bearer <key>" \
 *        -H 'Content-Type: application/json' -d '{"text":"hello"}'
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        // echo feature(若 features:sync 已從 api 帶入則沿用;否則自建,讓本 seeder 自足)。
        $echo = Feature::updateOrCreate(
            ['code' => 'echo'],
            ['name' => 'Echo (demo)', 'unit' => 'characters', 'mode' => 'sync', 'status' => 'active'],
        );

        $plan = Plan::updateOrCreate(
            ['code' => 'demo'],
            ['name' => 'Demo', 'price_monthly' => 0, 'currency' => 'TWD', 'status' => 'active'],
        );
        $plan->planFeatureQuotas()->updateOrCreate(
            ['feature_id' => $echo->id],
            ['included_quota' => 100000, 'overage_unit_price' => null, 'overage_block_size' => 1, 'rate_limit_per_min' => 60],
        );

        $member = Member::firstOrCreate(
            ['email' => 'demo@echo.test'],
            // password 'demo1234':讓 front-member 自助前端能用此帳號登入。
            ['name' => 'Echo Demo', 'password' => 'demo1234', 'status' => 'active', 'invoice_type' => 'b2c'],
        );
        // 既有 demo 會員(舊 seed,無密碼)補上,確保能登入。
        if ($member->password === null) {
            $member->update(['password' => 'demo1234']);
        }

        $subscription = Subscription::updateOrCreate(
            ['member_id' => $member->id, 'plan_id' => $plan->id],
            [
                'status' => 'active',
                'current_period_start' => Carbon::now()->startOfMonth(),
                'current_period_end' => Carbon::now()->startOfMonth()->addMonth(),
                'gateway' => 'manual',
            ],
        );

        $existing = ApiKey::where('subscription_id', $subscription->id)->first();
        if ($existing !== null) {
            $this->command?->info('Demo api_key 已存在(明文不重印)。重發請先撤銷舊金鑰。');
            $this->warm($existing);

            return;
        }

        $plain = 'sk_live_'.Str::random(32);
        $apiKey = ApiKey::create([
            'member_id' => $member->id,
            'subscription_id' => $subscription->id,
            'name' => 'Echo demo key',
            'key_prefix' => substr($plain, 0, 12),
            'key_hash' => hash('sha256', $plain),
            'status' => 'active',
        ]);

        $this->command?->warn('DEMO API KEY(只顯示一次):'.$plain);
        $this->warm($apiKey);
    }

    private function warm(ApiKey $apiKey): void
    {
        try {
            $apiKey->load(['subscription.plan.planFeatureQuotas.feature', 'whitelistEntries']);
            app(EntitlementService::class)->cache($apiKey);
            $this->command?->info('已預熱權益快照 ent:'.$apiKey->key_hash);
        } catch (Throwable $e) {
            $this->command?->warn('預熱快照失敗(Redis?):'.$e->getMessage());
        }
    }
}
