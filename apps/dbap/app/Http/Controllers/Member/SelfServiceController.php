<?php

namespace App\Http\Controllers\Member;

use App\Http\Controllers\Controller;
use App\Http\Resources\Member\ApiKeyResource;
use App\Http\Resources\Member\InvoiceResource;
use App\Http\Resources\Member\SubscriptionResource;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Subscription;
use App\Models\UsageRecord;
use App\Services\Payment\MockPaymentGateway;
use App\Support\OverageCalculator;
use App\Support\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 會員自助(#8)。訂閱戶登入後查詢「自己的」訂閱 / 用量 / 帳單 / 金鑰。
 * 全部以 $request->user()(tokenable = Member)為範圍,不接受任何外部 id → 杜絕跨會員 IDOR。
 * 只讀:金流 / 權益寫入一律走管理端(鐵則1)。
 */
class SelfServiceController extends Controller
{
    /** 目前登入的會員。路由掛在 auth:member 後面,所以這裡必然是 Member。 */
    private function member(Request $request): Member
    {
        $member = $request->user();
        assert($member instanceof Member);

        return $member;
    }

    /** GET /member/overview — 儀表板聚合(生效訂閱 + 本期用量 + 近期帳單 + 金鑰數)。 */
    public function overview(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $active = $this->liveSubscription($member)?->load(['plan', 'scheduledPlan']);

        return response()->json([
            'member' => [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'company' => $member->company,
            ],
            'active_subscription' => $active ? SubscriptionResource::make($active) : null,
            'usage' => $active ? $this->usageVsQuota($active) : [],
            'recent_invoices' => $active
                ? InvoiceResource::collection($active->invoices()->latest('period_start')->limit(6)->get())
                : [],
            'api_key_count' => $member->apiKeys()->where('status', 'active')->count(),
            'mock_payment_enabled' => MockPaymentGateway::isEnabled(),
        ]);
    }

    /** GET /member/subscriptions — 自己的訂閱。 */
    public function subscriptions(Request $request): JsonResponse
    {
        return response()->json(
            SubscriptionResource::collection(
                $this->member($request)->subscriptions()->with(['plan', 'scheduledPlan'])->latest()->get()
            )
        );
    }

    /** GET /member/usage — 生效訂閱的本期用量 vs 配額。 */
    public function usage(Request $request): JsonResponse
    {
        $active = $this->liveSubscription($this->member($request));

        return response()->json([
            'subscription_id' => $active?->id,
            'period' => $active ? [
                'start' => $active->current_period_start,
                'end' => $active->current_period_end,
            ] : null,
            'usage' => $active ? $this->usageVsQuota($active) : [],
        ]);
    }

    /** GET /member/invoices — 自己的帳單(分頁)。 */
    public function invoices(Request $request): JsonResponse
    {
        $subIds = $this->member($request)->subscriptions()->pluck('id');

        $invoices = Invoice::query()
            ->whereIn('subscription_id', $subIds)
            ->latest('period_start')
            ->paginate(Pagination::perPage($request, 20));

        // through():保留 paginator 原本的分頁欄位(current_page / last_page…),
        // 只把每一筆換成 Resource 的欄位白名單(BE-44)。
        return response()->json(
            $invoices->through(fn ($invoice) => InvoiceResource::make($invoice)->resolve())
        );
    }

    /** GET /member/api-keys — 自己的金鑰(僅安全欄位,絕不含 key_hash / 明文)。 */
    public function apiKeys(Request $request): JsonResponse
    {
        return response()->json(
            ApiKeyResource::collection($this->member($request)->apiKeys()->latest()->get())
        );
    }

    /**
     * 目前生效的訂閱:依 LIVE_STATUSES 的優先序挑(active > trialing > past_due)。
     * 只認 active 的話,試用中 / 催繳寬限內的會員自助頁看不到自己的用量與帳單(P2-8)。
     */
    private function liveSubscription(Member $member): ?Subscription
    {
        return $member->subscriptions()
            ->whereIn('status', Subscription::LIVE_STATUSES)
            ->orderByRaw("field(status, 'active', 'trialing', 'past_due')")
            ->latest()
            ->first();
    }

    /**
     * 本期用量 vs 配額(每 feature)。半開區間 [start, end),與 BillingService 一致。
     *
     * @return array<int, array<string, mixed>>
     */
    private function usageVsQuota(Subscription $subscription): array
    {
        $subscription->loadMissing('plan.planFeatureQuotas.feature');
        $plan = $subscription->plan;
        if ($plan === null) {
            return [];
        }

        $used = UsageRecord::query()
            ->where('subscription_id', $subscription->id)
            ->where('status', 'success')
            ->where('occurred_at', '>=', $subscription->current_period_start)
            ->where('occurred_at', '<', $subscription->current_period_end)
            ->selectRaw('feature_id, sum(units) as units')
            ->groupBy('feature_id')
            ->pluck('units', 'feature_id');

        $rows = [];
        foreach ($plan->planFeatureQuotas as $quota) {
            $feature = $quota->feature;
            if ($feature === null) {
                continue;
            }
            $usedUnits = (int) ($used[$quota->feature_id] ?? 0);
            $rows[] = [
                'feature' => $feature->code,
                'unit' => $feature->unit,
                'used' => $usedUnits,
                'included_quota' => $quota->included_quota,
                'overage_cap' => $quota->overage_cap,
                'overage_allowed' => $quota->overage_unit_price !== null,
                // 本期預估超量(D6):與關帳用同一個公式(OverageCalculator),只是用量是「目前已回報」的數字。
                'overage_units' => OverageCalculator::units($quota, $usedUnits),
                'overage_unit_price' => $quota->overage_unit_price,
                'overage_block_size' => $quota->overage_block_size,
                'estimated_overage_amount' => OverageCalculator::display(OverageCalculator::fee($quota, $usedUnits)),
                'currency' => $plan->currency,
            ];
        }

        return $rows;
    }
}
