<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\ActivityLogger;
use App\Services\AuditLogger;
use App\Services\BillingService;
use App\Services\EntitlementService;
use App\Support\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * 訂閱管理(REQUIREMENTS §5)。建立、升降級、暫停/恢復/取消、調整期間。
 * 任何影響資格的變動(換方案 / 期間 / 狀態)後刷新 Redis 快照(CONTRACTS §2.1)。
 */
class SubscriptionController extends Controller
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly BillingService $billing,
    ) {}

    /** GET /admin/subscriptions?member_id=&status= */
    public function index(Request $request): JsonResponse
    {
        $subs = Subscription::query()
            ->with([
                'member:id,name,email',
                'plan:id,code,name,price_monthly,currency',
                'scheduledPlan:id,code,name,price_monthly,currency',
            ])
            ->when($request->integer('member_id'), fn ($q, $id) => $q->where('member_id', $id))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->latest()
            ->paginate(Pagination::perPage($request, 20));

        return response()->json($subs);
    }

    /** GET /admin/subscriptions/{subscription} */
    public function show(Subscription $subscription): JsonResponse
    {
        return response()->json(
            $subscription->load(['member', 'plan.planFeatureQuotas.feature', 'scheduledPlan', 'apiKeys', 'invoices'])
        );
    }

    /** POST /admin/subscriptions */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'status' => ['sometimes', 'in:trialing,active,past_due,canceled,suspended'],
            'current_period_start' => ['sometimes', 'date'],
            'current_period_end' => ['sometimes', 'date', 'after:current_period_start'],
            'gateway' => ['sometimes', 'in:ecpay,newebpay,manual,mock'],
        ]);

        // #6:封存方案不接新訂閱(封存語意 = 不可新訂閱 / 不可轉入,既有訂閱沿用)。
        if (Plan::whereKey($data['plan_id'])->value('status') !== 'active') {
            throw ValidationException::withMessages(['plan_id' => ['方案已封存,無法建立新訂閱。']]);
        }

        $start = isset($data['current_period_start']) ? Carbon::parse($data['current_period_start']) : Carbon::now();
        $end = isset($data['current_period_end']) ? Carbon::parse($data['current_period_end']) : (clone $start)->addMonth();

        $subscription = Subscription::create([
            'member_id' => $data['member_id'],
            'plan_id' => $data['plan_id'],
            'status' => $data['status'] ?? 'active',
            'current_period_start' => $start,
            'current_period_end' => $end,
            'gateway' => $data['gateway'] ?? 'manual',
        ]);

        AuditLogger::record('subscription.create', $subscription, ['plan_id' => $subscription->plan_id]);
        ActivityLogger::record($subscription->member, 'subscription', '建立訂閱', ['plan_id' => $subscription->plan_id]);

        return response()->json($subscription->load('plan'), 201);
    }

    /** PUT /admin/subscriptions/{subscription} — 換方案(升降級)/ 調整期間。 */
    public function update(Request $request, Subscription $subscription): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['sometimes', 'integer', 'exists:plans,id'],
            'current_period_start' => ['sometimes', 'date'],
            'current_period_end' => ['sometimes', 'date', 'after:current_period_start'],
        ]);

        $planChanged = isset($data['plan_id']) && (int) $data['plan_id'] !== $subscription->plan_id;
        $fromPlan = $subscription->plan_id;

        // #7:不可轉入封存方案(既有訂閱維持原方案沿用,調整期間等不受影響)。
        if ($planChanged && Plan::whereKey($data['plan_id'])->value('status') !== 'active') {
            throw ValidationException::withMessages(['plan_id' => ['目標方案已封存,無法轉入。']]);
        }

        $subscription->fill($data)->save();
        $this->entitlements->refreshSubscription($subscription);

        if ($planChanged) {
            AuditLogger::record('subscription.change_plan', $subscription, ['from' => $fromPlan, 'to' => $subscription->plan_id]);
            ActivityLogger::record($subscription->member, 'subscription', "換方案 #{$fromPlan} → #{$subscription->plan_id}");
        } else {
            AuditLogger::record('subscription.update', $subscription, ['changed' => array_keys($data)]);
        }

        return response()->json($subscription->load('plan'));
    }

    /** POST /admin/subscriptions/{subscription}/suspend */
    public function suspend(Subscription $subscription): JsonResponse
    {
        return $this->transition($subscription, 'suspended', ['active', 'trialing', 'past_due'], 'subscription.suspend', '暫停訂閱');
    }

    /** POST /admin/subscriptions/{subscription}/resume — 只能恢復被暫停的訂閱。 */
    public function resume(Subscription $subscription): JsonResponse
    {
        return $this->transition($subscription, 'active', ['suspended'], 'subscription.resume', '恢復訂閱');
    }

    /** POST /admin/subscriptions/{subscription}/cancel */
    public function cancel(Subscription $subscription): JsonResponse
    {
        if ($subscription->status === 'canceled') {
            return response()->json(['message' => '訂閱已是取消狀態。'], 422);
        }

        $subscription->update(['status' => 'canceled', 'canceled_at' => Carbon::now()]);
        $this->entitlements->refreshSubscription($subscription);   // 非 live → 清掉金鑰快照

        AuditLogger::record('subscription.cancel', $subscription);
        ActivityLogger::record($subscription->member, 'subscription', '取消訂閱');

        return response()->json($subscription);
    }

    /**
     * POST /admin/subscriptions/{subscription}/close-period — 手動關帳(CONTRACTS §6.1)。
     * 預設只關「已到期」的本期;body force=true 可強制提前關。冪等:已關過回 200 + 既有 invoice。
     * 試用中的訂閱 → 轉正式(converted=true、invoice=null,回 200:沒有新資源被建立)。
     */
    public function closePeriod(Request $request, Subscription $subscription): JsonResponse
    {
        $actor = Auth::id();
        $result = $this->billing->closePeriod($subscription, is_int($actor) ? $actor : null, $request->boolean('force'));

        return response()->json([
            'closed' => $result['closed'],
            'converted' => $result['converted'] ?? false,
            'reason' => $result['reason'] ?? null,
            'invoice' => $result['invoice'],
        ], $result['closed'] && $result['invoice'] !== null ? 201 : 200);
    }

    /**
     * 狀態轉移守衛:只允許從 $allowedFrom 內的狀態轉為 $status,否則 422。
     * 轉回 active 時一併清掉 canceled_at(避免恢復後留著取消時間造成資料矛盾)。
     *
     * @param  list<string>  $allowedFrom
     */
    private function transition(Subscription $subscription, string $status, array $allowedFrom, string $action, string $summary): JsonResponse
    {
        if (! in_array($subscription->status, $allowedFrom, true)) {
            return response()->json(['message' => "無法從 {$subscription->status} 轉為 {$status}。"], 422);
        }

        $attrs = ['status' => $status];
        if ($status === 'active') {
            $attrs['canceled_at'] = null;
            $attrs['delinquent_at'] = null;   // 管理員手動恢復即解除催繳標記(否則付款事件會誤判)。
        }
        $subscription->update($attrs);
        $this->entitlements->refreshSubscription($subscription);

        AuditLogger::record($action, $subscription, ['status' => $status]);
        ActivityLogger::record($subscription->member, 'subscription', $summary);

        return response()->json($subscription);
    }
}
