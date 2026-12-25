<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/**
 * 授權宣告掃描(04-後端 C4.1 / BE-23:「預設拒絕,沒有授權宣告的端點 CI 不放行」)。
 *
 * 掃 admin/* 與 member/*:每一支都必須掛 auth guard,且(除了白名單)必須掛
 * permission / role 中介層。白名單只放「登入後人人可用」的端點,而且要寫理由——
 * 這樣新增端點時漏掛權限會在 CI 就被抓到,而不是等別人試出來。
 */
class CheckRouteAuthz extends Command
{
    protected $signature = 'route:authz-check';

    protected $description = '檢查 admin/member 端點是否都有認證與授權宣告(BE-23)';

    /**
     * 不需要授權宣告的端點 → 路由名稱(method + uri)=> 理由。
     *
     * @var array<string, string>
     */
    private const ALLOWED = [
        // 認證前就要能打
        'GET admin/csrf-cookie' => 'CSRF cookie:登入前置',
        'POST admin/login' => '登入本身',
        'GET admin/branding' => '登入頁品牌外觀(公開唯讀,不含業務資料)',
        'GET member/csrf-cookie' => 'CSRF cookie:登入前置',
        'POST member/login' => '登入本身',
        'GET member/public-plans' => '公開定價頁(唯讀已上架方案,不含任何會員資料)',
        'POST member/register' => '會員公開自助註冊(有 member-register IP 限流,須驗證信箱後才登入)',
        'POST member/verify-email' => '會員信箱 6 碼驗證(有 login 節流,驗證成功才發 session)',
        'POST member/resend-verification' => '重寄會員信箱驗證碼(有 member-register 限流,固定回 200 防枚舉)',
        'GET member/branding' => '登入頁品牌外觀(公開唯讀,不含業務資料)',
        'GET member/auth/broker/redirect' => 'Google 登入本身(轉址到 broker;已登入時 = 綁定自己)',
        'GET member/auth/broker/callback' => 'Google 登入本身(身分由 broker 驗證,綁定規則見 MemberAccountResolver)',
        // 登入後人人可用(資料範圍已由 user() 收斂)
        'GET admin/me' => '自己的 profile',
        'POST admin/logout' => '登出自己',
        'PUT admin/account/setup' => '設定自己的帳密',
        'PUT admin/account/password' => '改自己的密碼',
        'POST admin/login/2fa' => '登入的第二步驟',
        'GET admin/account/2fa' => '自己的 2FA 狀態',
        'POST admin/account/2fa' => '啟用自己的 2FA',
        'PUT admin/account/2fa' => '確認自己的 2FA',
        'DELETE admin/account/2fa' => '停用自己的 2FA',
        'GET admin/dashboard' => '著陸頁彙總(唯讀,不細分權限)',
        'POST admin/system/client-errors' => '前端錯誤回報',
        'GET member/me' => '自己的 profile',
        'POST member/logout' => '登出自己',
        'PUT member/account/password' => '改自己的密碼',
        'DELETE member/account/broker' => '解除自己的 Google 綁定',
        'POST member/client-errors' => '前端錯誤回報',
        // 會員自助:全部端點都以 $request->user() 為範圍,沒有跨會員參數
        'GET member/overview' => '自助:只讀自己的資料',
        'GET member/subscriptions' => '自助:只讀自己的資料',
        'GET member/usage' => '自助:只讀自己的資料',
        'GET member/invoices' => '自助:只讀自己的資料',
        'GET member/api-keys' => '自助:只讀自己的資料',
        'POST member/api-keys' => '自助:只能對自己的生效訂閱發行(controller 以 user() 收斂 + 每訂閱上限)',
        'DELETE member/api-keys/{apiKey}' => '自助:只能撤銷自己的金鑰(非本人一律 404)',
        'GET member/plans' => '自助:檢視可訂閱的公開啟用方案',
        'GET member/plans/{plan}/change-preview' => '自助:試算自己訂閱切換方案的差額或降級生效日',
        'POST member/checkout/subscribe' => '自助:只能為自己建立訂閱或升級結帳單(PAYMENT_MOCK_ENABLED=false 時 404)',
        'POST member/invoices/{invoice}/checkout' => '自助:只能補繳自己的已開立帳單(非本人一律 404)',
        'POST member/subscriptions/{subscription}/cancel' => '自助:只能取消自己的訂閱(非本人一律 404)',
        'POST member/subscriptions/{subscription}/reactivate' => '自助:只能恢復自己的期末取消預約(非本人一律 404)',
        'POST member/subscriptions/{subscription}/schedule-downgrade' => '自助:只能為自己的訂閱預約下期降級(非本人一律 404)',
        'DELETE member/subscriptions/{subscription}/schedule-downgrade' => '自助:只能取消自己訂閱的預約降級(非本人一律 404)',
        'POST member/subscriptions/{subscription}/payment-method' => '自助:只能更換自己訂閱的付款卡片(非本人一律 404)',
        'GET member/billing-profile' => '自助:讀取自己的統編與發票載具設定',
        'PUT member/billing-profile' => '自助:更新自己的統編與發票載具設定',
        'GET member/mock-gateway/transactions/{merchantTradeNo}' => '自助:假收銀台讀取自己的結帳單(非本人一律 404)',
        'POST member/mock-gateway/transactions/{merchantTradeNo}/submit' => '自助:假收銀台送出自己的模擬付款(非本人一律 404)',
    ];

    public function handle(): int
    {
        $problems = [];
        $checked = 0;
        $usedAllowances = [];

        /** @var array<int, RoutingRoute> $routes */
        $routes = Route::getRoutes()->getRoutes();

        foreach ($routes as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'admin/') && ! str_starts_with($uri, 'member/')) {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }

                $id = "$method $uri";
                $hasAuth = $this->matches($middleware, 'auth:');
                $hasAuthz = $this->matches($middleware, 'permission:') || $this->matches($middleware, 'role:')
                    || $this->matches($middleware, 'role_or_permission:');

                $checked++;
                if (array_key_exists($id, self::ALLOWED)) {
                    $usedAllowances[$id] = true;

                    continue;
                }
                if (! $hasAuth) {
                    $problems[] = "$id — 沒有 auth guard";
                } elseif (! $hasAuthz) {
                    $problems[] = "$id — 有認證但沒有授權宣告(permission/role)";
                }
            }
        }

        // 白名單裡對不上任何路由的項目 = 已經爛掉的例外,留著只會讓下一個人以為有在把關。
        foreach (array_keys(self::ALLOWED) as $id) {
            if (! isset($usedAllowances[$id])) {
                $problems[] = "$id — 白名單裡有這條,但路由不存在(請移除)";
            }
        }

        if ($problems !== []) {
            $this->error('以下端點缺少授權宣告(BE-23);若確實不需要,請加進 CheckRouteAuthz::ALLOWED 並寫上理由:');
            foreach ($problems as $p) {
                $this->line("  - $p");
            }

            return self::FAILURE;
        }

        $this->info("授權宣告檢查通過:掃描 {$checked} 支 admin/member 端點,全部有認證與授權宣告。");

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $middleware
     */
    private function matches(array $middleware, string $prefix): bool
    {
        foreach ($middleware as $m) {
            if (str_starts_with($m, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
