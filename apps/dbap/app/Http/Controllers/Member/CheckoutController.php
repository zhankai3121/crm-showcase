<?php

namespace App\Http\Controllers\Member;

use App\Http\Controllers\Controller;
use App\Http\Resources\Member\ApiKeyResource;
use App\Http\Resources\Member\PaymentTransactionResource;
use App\Http\Resources\Member\PlanResource;
use App\Http\Resources\Member\SubscriptionResource;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\ActivityLogger;
use App\Services\ApiKeyService;
use App\Services\AuditLogger;
use App\Services\EntitlementService;
use App\Services\Payment\InvalidWebhookSignatureException;
use App\Services\Payment\MockPaymentGateway;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaymentWebhookProcessor;
use App\Support\ProrationCalculator;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * 會員自助結帳、升降級(補差額 / 排程降級)、期末取消與恢復、換卡、統編載具與假收銀台端點。
 *
 * 所有需登入端點一律以 $request->user() 收斂範圍(非本人資源回 404,杜絕 IDOR)。
 */
class CheckoutController extends Controller
{
    /** @var array<string, array{paid: bool, event_type: string, reason: ?string}> */
    private const SCENARIOS = [
        'success' => ['paid' => true, 'event_type' => 'checkout.paid', 'reason' => null],
        'declined' => ['paid' => false, 'event_type' => 'checkout.failed', 'reason' => '發卡銀行拒絕授權(模擬刷卡失敗)'],
        'insufficient_funds' => ['paid' => false, 'event_type' => 'checkout.failed', 'reason' => '卡片額度不足(模擬餘額不足)'],
        'three_ds_failed' => ['paid' => false, 'event_type' => 'checkout.failed', 'reason' => '3D Secure 驗證失敗'],
        'cancel' => ['paid' => false, 'event_type' => 'checkout.canceled', 'reason' => '使用者取消付款'],
    ];

    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly PaymentWebhookProcessor $webhookProcessor,
        private readonly EntitlementService $entitlements,
        private readonly ApiKeyService $apiKeys,
    ) {}

    private function member(Request $request): Member
    {
        $member = $request->user();
        assert($member instanceof Member);

        return $member;
    }

    /** GET /member/plans 與 GET /member/public-plans — 已上架且啟用的可訂閱方案清單。 */
    public function plans(): JsonResponse
    {
        $plans = Plan::query()
            ->where('status', 'active')
            ->where('is_public', true)
            ->with('planFeatureQuotas.feature')
            ->orderBy('price_monthly')
            ->get();

        return response()->json([
            'mock_payment_enabled' => MockPaymentGateway::isEnabled(),
            'plans' => PlanResource::collection($plans),
        ]);
    }

    /** GET /member/plans/{plan}/change-preview — 試算切換到目標方案的模式(新購 / 補差額升級 / 排程降級)。 */
    public function changePreview(Request $request, Plan $plan): JsonResponse
    {
        if ($plan->status !== 'active' || ! $plan->is_public) {
            abort(404);
        }

        $member = $this->member($request);
        $live = $this->liveSubscription($member);
        $currentPlan = $live?->plan;

        if ($live === null || $currentPlan === null) {
            return response()->json([
                'mode' => 'new',
                'amount' => (string) $plan->price_monthly,
                'currency' => $plan->currency,
                'effective_at' => 'immediate',
            ]);
        }

        if ($currentPlan->id === $plan->id) {
            return response()->json([
                'mode' => 'same',
                'amount' => '0.00',
                'currency' => $plan->currency,
                'effective_at' => 'none',
            ]);
        }

        $sameCurrency = strtoupper($currentPlan->currency) === strtoupper($plan->currency);
        $targetHigher = BigDecimal::of($plan->price_monthly)->isGreaterThan(BigDecimal::of($currentPlan->price_monthly));

        if ($sameCurrency && $targetHigher) {
            $calc = ProrationCalculator::calculate(
                $currentPlan->price_monthly,
                $plan->price_monthly,
                $live->current_period_start,
                $live->current_period_end,
            );

            return response()->json([
                'mode' => 'upgrade',
                'amount' => $calc['due_amount'],
                'credit_amount' => $calc['credit_amount'],
                'new_period_cost' => $calc['new_period_cost'],
                'remaining_days' => $calc['remaining_days'],
                'total_days' => $calc['total_days'],
                'currency' => $plan->currency,
                'effective_at' => 'immediate',
            ]);
        }

        if ($sameCurrency) {
            return response()->json([
                'mode' => 'downgrade',
                'amount' => '0.00',
                'next_period_price' => (string) $plan->price_monthly,
                'currency' => $plan->currency,
                'effective_at' => $live->current_period_end->toIso8601ZuluString(),
            ]);
        }

        return response()->json([
            'mode' => 'new',
            'amount' => (string) $plan->price_monthly,
            'currency' => $plan->currency,
            'effective_at' => 'immediate',
        ]);
    }

    /** POST /member/checkout/subscribe — 建立新訂閱或期中升級補差額結帳單。 */
    public function subscribe(Request $request): JsonResponse
    {
        abort_unless(MockPaymentGateway::isEnabled(), 404);

        $member = $this->member($request);
        $data = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
        ]);

        $plan = Plan::query()
            ->whereKey($data['plan_id'])
            ->where('status', 'active')
            ->where('is_public', true)
            ->first();
        if ($plan === null) {
            return response()->json(['message' => '此方案未開放自助訂閱或已封存。'], 422);
        }

        $live = $this->liveSubscription($member);
        $currentPlan = $live?->plan;

        if ($live !== null && $currentPlan !== null && $currentPlan->id === $plan->id) {
            return response()->json(['message' => '您目前已在使用此方案,無需重複訂閱。'], 422);
        }

        $type = 'subscribe';
        $amount = (string) $plan->price_monthly;
        $subscriptionId = null;
        $meta = null;

        if ($live !== null && $currentPlan !== null
            && strtoupper($currentPlan->currency) === strtoupper($plan->currency)) {
            $isUpgrade = BigDecimal::of($plan->price_monthly)->isGreaterThan(BigDecimal::of($currentPlan->price_monthly));
            if (! $isUpgrade) {
                return response()->json(['message' => '降級方案將於下期生效,請使用「預約下期降級」。'], 422);
            }

            $proration = ProrationCalculator::calculate(
                $currentPlan->price_monthly,
                $plan->price_monthly,
                $live->current_period_start,
                $live->current_period_end,
            );
            $type = 'upgrade';
            $amount = $proration['due_amount'];
            $subscriptionId = $live->id;
            $meta = [
                'from_plan_id' => $currentPlan->id,
                'proration' => $proration,
            ];
        }

        $tx = PaymentTransaction::create([
            'merchant_trade_no' => $this->generateTradeNo(),
            'gateway' => MockPaymentGateway::CODE,
            'type' => $type,
            'status' => 'pending',
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'subscription_id' => $subscriptionId,
            'amount' => $amount,
            'currency' => $plan->currency,
            'meta' => $meta,
        ])->load('plan');

        $checkout = $this->gateways->mock()->buildCheckout(
            $tx,
            returnUrl: '/',
            notifyUrl: '/webhooks/payment/mock',
        );

        AuditLogger::record('payment.checkout_created', $tx, [
            'type' => $type,
            'plan_id' => $plan->id,
            'amount' => $tx->amount,
            'currency' => $tx->currency,
        ]);

        return response()->json([
            'transaction' => PaymentTransactionResource::make($tx),
            'checkout' => $checkout->toArray(),
        ], 201);
    }

    /** POST /member/subscriptions/{subscription}/schedule-downgrade — 預約下期開始降級方案。 */
    public function scheduleDowngrade(Request $request, Subscription $subscription): JsonResponse
    {
        $member = $this->member($request);
        if ($subscription->member_id !== $member->id) {
            abort(404);
        }

        if (! in_array($subscription->status, Subscription::LIVE_STATUSES, true)) {
            return response()->json(['message' => '只有生效中的訂閱可以預約下期降級。'], 422);
        }

        $data = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
        ]);

        $target = Plan::query()
            ->whereKey($data['plan_id'])
            ->where('status', 'active')
            ->where('is_public', true)
            ->first();
        if ($target === null) {
            return response()->json(['message' => '目標方案未開放自助訂閱或已封存。'], 422);
        }

        $current = $subscription->plan;
        if ($current !== null && $current->id === $target->id) {
            return response()->json(['message' => '您目前已經在使用此方案。'], 422);
        }
        if ($current !== null
            && strtoupper($current->currency) === strtoupper($target->currency)
            && BigDecimal::of($target->price_monthly)->isGreaterThan(BigDecimal::of($current->price_monthly))) {
            return response()->json(['message' => '目標方案月費高於目前方案,請走即時升級補差額流程。'], 422);
        }

        $subscription->update([
            'scheduled_plan_id' => $target->id,
            'cancel_at_period_end' => false,
        ]);

        AuditLogger::record('subscription.schedule_downgrade', $subscription, [
            'from_plan_id' => $subscription->plan_id,
            'scheduled_plan_id' => $target->id,
        ]);
        ActivityLogger::record(
            $member,
            'subscription',
            "預約下期降級至 {$target->name}(將於 {$subscription->current_period_end->toDateString()} 生效)",
            ['subscription_id' => $subscription->id, 'scheduled_plan_id' => $target->id],
        );

        return response()->json(SubscriptionResource::make($subscription->refresh()->load(['plan', 'scheduledPlan'])));
    }

    /** DELETE /member/subscriptions/{subscription}/schedule-downgrade — 取消預約降級。 */
    public function cancelScheduledDowngrade(Request $request, Subscription $subscription): JsonResponse
    {
        $member = $this->member($request);
        if ($subscription->member_id !== $member->id) {
            abort(404);
        }

        $subscription->update(['scheduled_plan_id' => null]);

        AuditLogger::record('subscription.cancel_scheduled_downgrade', $subscription);
        ActivityLogger::record($member, 'subscription', "取消預約降級(維持原方案,訂閱 #{$subscription->id})");

        return response()->json(SubscriptionResource::make($subscription->refresh()->load(['plan', 'scheduledPlan'])));
    }

    /** POST /member/invoices/{invoice}/checkout — 線上補繳未付帳單(issued)。 */
    public function payInvoice(Request $request, Invoice $invoice): JsonResponse
    {
        abort_unless(MockPaymentGateway::isEnabled(), 404);

        $member = $this->member($request);
        $invoice->loadMissing('subscription.plan');

        // IDOR 防護:非本人帳單一律 404,不洩露該帳單是否存在。
        if ($invoice->subscription?->member_id !== $member->id) {
            abort(404);
        }

        if ($invoice->status !== 'issued') {
            return response()->json(['message' => "只有已開立未付(issued)的帳單可以線上付款(目前 {$invoice->status})。"], 422);
        }

        $tx = PaymentTransaction::create([
            'merchant_trade_no' => $this->generateTradeNo(),
            'gateway' => MockPaymentGateway::CODE,
            'type' => 'invoice_pay',
            'status' => 'pending',
            'member_id' => $member->id,
            'plan_id' => $invoice->subscription->plan_id,
            'subscription_id' => $invoice->subscription_id,
            'invoice_id' => $invoice->id,
            'amount' => $invoice->total_amount,
            'currency' => $invoice->currency,
        ])->load(['plan', 'invoice']);

        $checkout = $this->gateways->mock()->buildCheckout(
            $tx,
            returnUrl: '/invoices',
            notifyUrl: '/webhooks/payment/mock',
        );

        AuditLogger::record('payment.checkout_created', $tx, [
            'type' => 'invoice_pay',
            'invoice_id' => $invoice->id,
            'amount' => $tx->amount,
            'currency' => $tx->currency,
        ]);

        return response()->json([
            'transaction' => PaymentTransactionResource::make($tx),
            'checkout' => $checkout->toArray(),
        ], 201);
    }

    /** POST /member/subscriptions/{subscription}/payment-method — 建立 $0 換卡授權結帳單。 */
    public function startCardUpdate(Request $request, Subscription $subscription): JsonResponse
    {
        abort_unless(MockPaymentGateway::isEnabled(), 404);

        $member = $this->member($request);
        if ($subscription->member_id !== $member->id) {
            abort(404);
        }

        if ($subscription->status === 'canceled') {
            return response()->json(['message' => '已取消的訂閱無法更換付款卡片。'], 422);
        }

        $subscription->loadMissing('plan');
        $plan = $subscription->plan;
        $tx = PaymentTransaction::create([
            'merchant_trade_no' => $this->generateTradeNo('CRD'),
            'gateway' => MockPaymentGateway::CODE,
            'type' => 'card_update',
            'status' => 'pending',
            'member_id' => $member->id,
            'plan_id' => $subscription->plan_id,
            'subscription_id' => $subscription->id,
            'amount' => '0.00',
            'currency' => $plan !== null ? $plan->currency : 'TWD',
        ])->load('plan');

        $checkout = $this->gateways->mock()->buildCheckout(
            $tx,
            returnUrl: '/plans',
            notifyUrl: '/webhooks/payment/mock',
        );

        AuditLogger::record('payment.card_update_started', $tx, [
            'subscription_id' => $subscription->id,
        ]);

        return response()->json([
            'transaction' => PaymentTransactionResource::make($tx),
            'checkout' => $checkout->toArray(),
        ], 201);
    }

    /** GET /member/mock-gateway/transactions/{merchantTradeNo} — 假收銀台讀取結帳單與簽章表單。 */
    public function showMockTransaction(Request $request, string $merchantTradeNo): JsonResponse
    {
        abort_unless(MockPaymentGateway::isEnabled(), 404);

        $member = $this->member($request);
        $tx = PaymentTransaction::query()
            ->where('merchant_trade_no', $merchantTradeNo)
            ->where('member_id', $member->id)
            ->with(['plan', 'invoice'])
            ->first();

        if ($tx === null) {
            abort(404);
        }

        $returnUrl = $tx->type === 'invoice_pay' ? '/invoices' : ($tx->type === 'card_update' ? '/plans' : '/');
        $checkout = $this->gateways->mock()->buildCheckout($tx, $returnUrl, '/webhooks/payment/mock');

        $successLabel = $tx->type === 'card_update'
            ? '模擬卡片驗證成功($0 授權更新綁定卡片)'
            : '模擬刷卡成功(即時回調 + 開立假發票)';

        return response()->json([
            'transaction' => PaymentTransactionResource::make($tx),
            'checkout' => $checkout->toArray(),
            'scenarios' => [
                ['key' => 'success', 'label' => $successLabel, 'kind' => 'success'],
                ['key' => 'declined', 'label' => '模擬刷卡被拒(發卡行拒絕授權)', 'kind' => 'danger'],
                ['key' => 'insufficient_funds', 'label' => '模擬餘額不足', 'kind' => 'danger'],
                ['key' => 'three_ds_failed', 'label' => '模擬 3DS 驗證失敗', 'kind' => 'danger'],
                ['key' => 'cancel', 'label' => '取消返回', 'kind' => 'neutral'],
            ],
            'test_cards' => [
                ['brand' => 'Visa', 'last4' => '4242', 'exp' => '12/2029', 'label' => 'Visa •••• 4242 (12/2029)'],
                ['brand' => 'Mastercard', 'last4' => '5555', 'exp' => '08/2028', 'label' => 'Mastercard •••• 5555 (08/2028)'],
                ['brand' => 'JCB', 'last4' => '3530', 'exp' => '05/2030', 'label' => 'JCB •••• 3530 (05/2030)'],
            ],
        ]);
    }

    /**
     * POST /member/mock-gateway/transactions/{merchantTradeNo}/submit
     * 假收銀台執行模擬扣款 / 換卡:走 HMAC 驗簽 + PaymentWebhookProcessor 冪等管線。
     * 新訂閱首購成功且尚無 API Key 時,自動發行第一把金鑰並一次性回傳明文(鐵則3)。
     */
    public function submitMockTransaction(Request $request, string $merchantTradeNo): JsonResponse
    {
        abort_unless(MockPaymentGateway::isEnabled(), 404);

        $member = $this->member($request);
        $tx = PaymentTransaction::query()
            ->where('merchant_trade_no', $merchantTradeNo)
            ->where('member_id', $member->id)
            ->with(['plan', 'subscription', 'invoice'])
            ->first();

        if ($tx === null) {
            abort(404);
        }

        if ($tx->status !== 'pending') {
            return response()->json(['message' => "此結帳單已處理完成(目前狀態:{$tx->status})。"], 422);
        }

        $data = $request->validate([
            'scenario' => ['required', 'string', 'in:success,declined,insufficient_funds,three_ds_failed,cancel'],
            'simulate_duplicate_webhook' => ['sometimes', 'boolean'],
            'checkout_fields' => ['sometimes', 'array'],
            'card_brand' => ['sometimes', 'string', 'max:32'],
            'card_last4' => ['sometimes', 'string', 'regex:/^\d{4}$/'],
            'card_exp' => ['sometimes', 'string', 'max:7'],
        ]);

        if (isset($data['checkout_fields']) && is_array($data['checkout_fields'])) {
            if (! $this->gateways->mock()->verifySignature($data['checkout_fields'])) {
                return response()->json(['message' => '結帳表單 CheckMacValue 簽章驗證失敗。'], 400);
            }
        }

        $spec = self::SCENARIOS[$data['scenario']];
        $eventType = $tx->type === 'card_update' && $spec['paid'] ? 'card.updated' : $spec['event_type'];

        $webhookPayload = $this->gateways->mock()->buildSignedWebhookPayload(
            transaction: $tx,
            eventType: $eventType,
            paid: $spec['paid'],
            failureReason: $spec['reason'],
            cardBrand: isset($data['card_brand']) ? (string) $data['card_brand'] : null,
            cardLast4: isset($data['card_last4']) ? (string) $data['card_last4'] : null,
            cardExp: isset($data['card_exp']) ? (string) $data['card_exp'] : null,
        );

        try {
            $firstResult = $this->webhookProcessor->process(MockPaymentGateway::CODE, $webhookPayload);
        } catch (InvalidWebhookSignatureException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }

        $duplicateResult = null;
        if (! empty($data['simulate_duplicate_webhook'])) {
            $duplicateResult = $this->webhookProcessor->process(MockPaymentGateway::CODE, $webhookPayload);
        }

        // 新訂閱首次開通且名下尚無 API 金鑰 → 自動發行第一把金鑰,明文只在這一次回應顯示(鐵則3)。
        $autoIssuedKey = null;
        $tx->refresh();
        if ($tx->type === 'subscribe' && $tx->status === 'paid' && $tx->subscription_id !== null) {
            $sub = Subscription::find($tx->subscription_id);
            if ($sub !== null && $sub->apiKeys()->count() === 0) {
                $issued = $this->apiKeys->issue($sub, 'Default API Key', null, 'member');
                $autoIssuedKey = [
                    'api_key' => ApiKeyResource::make($issued['key']),
                    'plaintext' => $issued['plaintext'],
                    'warning' => '這是系統自動為您發行的第一把 API 金鑰,明文只會顯示這一次,請立即妥善保存。',
                ];
            }
        }

        return response()->json([
            'transaction' => PaymentTransactionResource::make($tx->load(['plan', 'invoice'])),
            'webhook_result' => $firstResult,
            'duplicate_replay_result' => $duplicateResult,
            'webhook_payload' => $webhookPayload,
            'auto_issued_api_key' => $autoIssuedKey,
        ]);
    }

    /**
     * POST /member/subscriptions/{subscription}/cancel
     * 預設走「期末取消」(cancel_at_period_end = true,保留服務至本期結束);
     * 傳 immediate=true 才當場終止並清掉 Redis 快照。
     */
    public function cancelSubscription(Request $request, Subscription $subscription): JsonResponse
    {
        $member = $this->member($request);
        if ($subscription->member_id !== $member->id) {
            abort(404);
        }

        if ($subscription->status === 'canceled') {
            return response()->json(['message' => '此訂閱已經是取消狀態。'], 422);
        }

        $immediate = $request->boolean('immediate', false);

        if ($immediate) {
            $subscription->update([
                'status' => 'canceled',
                'canceled_at' => Carbon::now(),
                'cancel_at_period_end' => false,
                'scheduled_plan_id' => null,
            ]);
            $this->entitlements->refreshSubscription($subscription);

            AuditLogger::record('subscription.member_cancel', $subscription, [
                'member_id' => $member->id,
                'immediate' => true,
            ]);
            ActivityLogger::record($member, 'subscription', "會員立即取消訂閱 #{$subscription->id}", [
                'subscription_id' => $subscription->id,
            ]);
        } else {
            $subscription->update([
                'cancel_at_period_end' => true,
                'scheduled_plan_id' => null,
            ]);

            AuditLogger::record('subscription.member_cancel_at_period_end', $subscription, [
                'member_id' => $member->id,
                'period_end' => $subscription->current_period_end->toIso8601ZuluString(),
            ]);
            ActivityLogger::record(
                $member,
                'subscription',
                "會員預約期末取消訂閱 #{$subscription->id}(服務保留至 {$subscription->current_period_end->toDateString()})",
                ['subscription_id' => $subscription->id],
            );
        }

        return response()->json(SubscriptionResource::make($subscription->refresh()->load(['plan', 'scheduledPlan'])));
    }

    /** POST /member/subscriptions/{subscription}/reactivate — 期末前反悔,恢復自動續訂。 */
    public function reactivateSubscription(Request $request, Subscription $subscription): JsonResponse
    {
        $member = $this->member($request);
        if ($subscription->member_id !== $member->id) {
            abort(404);
        }

        if (! in_array($subscription->status, Subscription::LIVE_STATUSES, true) || ! $subscription->cancel_at_period_end) {
            return response()->json(['message' => '此訂閱目前沒有待執行的期末取消預約。'], 422);
        }

        $subscription->update(['cancel_at_period_end' => false]);

        AuditLogger::record('subscription.member_reactivate', $subscription, [
            'member_id' => $member->id,
        ]);
        ActivityLogger::record($member, 'subscription', "會員恢復訂閱 #{$subscription->id} 自動續訂");

        return response()->json(SubscriptionResource::make($subscription->refresh()->load(['plan', 'scheduledPlan'])));
    }

    /** GET /member/billing-profile — 讀取會員統編與電子發票載具設定。 */
    public function billingProfile(Request $request): JsonResponse
    {
        $member = $this->member($request);

        return response()->json([
            'company' => $member->company,
            'invoice_type' => $member->invoice_type,
            'tax_id' => $member->tax_id,
            'carrier_type' => $member->carrier_type,
            'carrier_code' => $member->carrier_code,
        ]);
    }

    /** PUT /member/billing-profile — 會員自助更新 B2B 統編或 B2C 電子發票載具。 */
    public function updateBillingProfile(Request $request): JsonResponse
    {
        $member = $this->member($request);

        $data = $request->validate([
            'company' => ['nullable', 'string', 'max:255'],
            'invoice_type' => ['required', 'in:b2c,b2b'],
            'tax_id' => ['nullable', 'string', 'regex:/^\d{8}$/'],
            'carrier_type' => ['required', 'in:none,mobile,natural_person,donate'],
            'carrier_code' => ['nullable', 'string', 'max:64'],
        ]);

        $taxId = isset($data['tax_id']) && $data['tax_id'] !== '' ? (string) $data['tax_id'] : null;
        $carrierType = (string) $data['carrier_type'];
        $carrierCode = isset($data['carrier_code']) && trim((string) $data['carrier_code']) !== ''
            ? strtoupper(trim((string) $data['carrier_code']))
            : null;

        if ($data['invoice_type'] === 'b2b') {
            if ($taxId === null) {
                throw ValidationException::withMessages(['tax_id' => ['選擇公司戶(B2B)發票時必須填寫 8 碼統一編號。']]);
            }
            $carrierType = 'none';
            $carrierCode = null;
        } else {
            $taxId = null;
            if ($carrierType === 'mobile' && ($carrierCode === null || preg_match('/^\/[0-9A-Z.+-]{7}$/', $carrierCode) !== 1)) {
                throw ValidationException::withMessages(['carrier_code' => ['手機條碼格式須為 / 開頭加 7 碼英數符號(例如 /AB12345)。']]);
            }
            if ($carrierType === 'natural_person' && ($carrierCode === null || preg_match('/^[A-Z]{2}\d{14}$/', $carrierCode) !== 1)) {
                throw ValidationException::withMessages(['carrier_code' => ['自然人憑證條碼格式須為 2 碼大寫英文加 14 碼數字。']]);
            }
            if ($carrierType === 'donate' && ($carrierCode === null || preg_match('/^\d{3,7}$/', $carrierCode) !== 1)) {
                throw ValidationException::withMessages(['carrier_code' => ['愛心捐贈碼須為 3 至 7 碼數字。']]);
            }
            if ($carrierType === 'none') {
                $carrierCode = null;
            }
        }

        $member->update([
            'company' => isset($data['company']) && trim((string) $data['company']) !== '' ? trim((string) $data['company']) : null,
            'invoice_type' => $data['invoice_type'],
            'tax_id' => $taxId,
            'carrier_type' => $carrierType,
            'carrier_code' => $carrierCode,
        ]);

        ActivityLogger::record($member, 'billing', "更新發票設定({$member->invoice_type}"
            .($taxId !== null ? ",統編 {$taxId}" : ($carrierCode !== null ? ",載具 {$carrierCode}" : '')).')');

        return response()->json([
            'company' => $member->company,
            'invoice_type' => $member->invoice_type,
            'tax_id' => $member->tax_id,
            'carrier_type' => $member->carrier_type,
            'carrier_code' => $member->carrier_code,
        ]);
    }

    private function liveSubscription(Member $member): ?Subscription
    {
        return $member->subscriptions()
            ->whereIn('status', Subscription::LIVE_STATUSES)
            ->orderByRaw("field(status, 'active', 'trialing', 'past_due')")
            ->with(['plan', 'scheduledPlan'])
            ->latest()
            ->first();
    }

    private function generateTradeNo(string $prefix = 'TXN'): string
    {
        return $prefix.Carbon::now()->format('YmdHis').strtoupper(Str::random(6));
    }
}
