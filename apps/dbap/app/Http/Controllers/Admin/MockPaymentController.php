<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentTransaction;
use App\Models\PaymentWebhookEvent;
use App\Models\Subscription;
use App\Services\AuditLogger;
use App\Services\BillingService;
use App\Services\Payment\InvalidWebhookSignatureException;
use App\Services\Payment\MockPaymentGateway;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaymentWebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * 後台假金流模擬器(借鏡 Stripe Test Clocks / Webhook Simulator)。
 *
 * 僅在 PAYMENT_MOCK_ENABLED=true 時允許執行模擬動作;status 端點恆回傳 200 供前端決定顯示與否。
 */
class MockPaymentController extends Controller
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly PaymentGatewayManager $gateways,
        private readonly PaymentWebhookProcessor $webhookProcessor,
    ) {}

    /** GET /admin/mock-payment/status */
    public function status(): JsonResponse
    {
        return response()->json([
            'enabled' => MockPaymentGateway::isEnabled(),
            'einvoice_auto_issue' => (bool) config('payment.mock.einvoice_auto_issue', true),
        ]);
    }

    /** GET /admin/mock-payment/events?subscription_id= */
    public function events(Request $request): JsonResponse
    {
        abort_unless(MockPaymentGateway::isEnabled(), 404);

        $subId = $request->integer('subscription_id');

        $transactions = PaymentTransaction::query()
            ->with(['member:id,name,email', 'plan:id,code,name'])
            ->when($subId > 0, fn ($q) => $q->where('subscription_id', $subId))
            ->latest()
            ->limit(25)
            ->get();

        $tradeNos = $subId > 0 ? $transactions->pluck('merchant_trade_no')->all() : null;

        $webhooks = PaymentWebhookEvent::query()
            ->when($tradeNos !== null, fn ($q) => $q->whereIn('merchant_trade_no', $tradeNos))
            ->latest()
            ->limit(25)
            ->get();

        return response()->json([
            'transactions' => $transactions,
            'webhooks' => $webhooks,
        ]);
    }

    /**
     * POST /admin/subscriptions/{subscription}/mock-payment/simulate
     * 對單筆訂閱一鍵模擬:下期續扣成功 / 扣款失敗進 past_due / 快轉逾期停權 / 重放 Webhook 驗冪等 / 竄改簽章驗防偽。
     */
    public function simulate(Request $request, Subscription $subscription): JsonResponse
    {
        abort_unless(MockPaymentGateway::isEnabled(), 404);

        $data = $request->validate([
            'scenario' => ['required', 'string', 'in:renew_success,renew_failed,dunning_overdue,replay_last_webhook,tampered_signature'],
        ]);

        return match ($data['scenario']) {
            'renew_success' => $this->simulateRenewal($subscription, paid: true),
            'renew_failed' => $this->simulateRenewal($subscription, paid: false),
            'dunning_overdue' => $this->simulateDunningOverdue($subscription),
            'replay_last_webhook' => $this->simulateReplayLastWebhook($subscription),
            'tampered_signature' => $this->simulateTamperedSignature($subscription),
            default => response()->json(['message' => '不支援的模擬情境。'], 422),
        };
    }

    private function simulateRenewal(Subscription $subscription, bool $paid): JsonResponse
    {
        if ($subscription->status === 'canceled') {
            return response()->json(['message' => '已取消的訂閱無法模擬定期定額續扣。'], 422);
        }

        // 先走正常 BillingService 關帳(試用會先轉正,正式訂閱會結算月費 + 超量並推進週期)。
        $closed = $this->billing->closePeriod($subscription, force: true);
        if ($closed['converted'] ?? false) {
            return response()->json([
                'scenario' => $paid ? 'renew_success' : 'renew_failed',
                'message' => '試用已轉為正式訂閱(試用期不開帳);再執行一次即可模擬第一期正式續扣。',
                'subscription' => $subscription->refresh()->load('plan'),
                'invoice' => null,
                'webhook_result' => null,
            ]);
        }

        $invoice = $closed['invoice'];
        if ($invoice === null) {
            return response()->json(['message' => '無法產生新一期帳單(原因:'.($closed['reason'] ?? 'unknown').')。'], 422);
        }

        // 開立帳單(draft → issued),比照真實金流「開帳即請求扣款」流程。
        if ($invoice->status === 'draft') {
            $invoice->update([
                'status' => 'issued',
                'issued_at' => Carbon::now(),
            ]);
        }

        $tx = PaymentTransaction::create([
            'merchant_trade_no' => 'REC'.Carbon::now()->format('YmdHis').strtoupper(Str::random(6)),
            'gateway' => MockPaymentGateway::CODE,
            'type' => 'recurring',
            'status' => 'pending',
            'member_id' => $subscription->member_id,
            'plan_id' => $subscription->plan_id,
            'subscription_id' => $subscription->id,
            'invoice_id' => $invoice->id,
            'amount' => $invoice->total_amount,
            'currency' => $invoice->currency,
            'gateway_subscription_ref' => $subscription->gateway_subscription_ref ?? 'MOCKSUB_'.$subscription->id,
        ]);

        $payload = $this->gateways->mock()->buildSignedWebhookPayload(
            transaction: $tx,
            eventType: $paid ? 'recurring.paid' : 'recurring.failed',
            paid: $paid,
            failureReason: $paid ? null : '定期定額扣款失敗(模擬信用卡過期/額度不足)',
        );

        $result = $this->webhookProcessor->process(MockPaymentGateway::CODE, $payload);

        return response()->json([
            'scenario' => $paid ? 'renew_success' : 'renew_failed',
            'message' => $result['message'],
            'subscription' => $subscription->refresh()->load('plan'),
            'invoice' => $invoice->refresh(),
            'transaction' => $tx->refresh(),
            'webhook_result' => $result,
            'webhook_payload' => $payload,
        ]);
    }

    private function simulateDunningOverdue(Subscription $subscription): JsonResponse
    {
        if ($subscription->status === 'canceled') {
            return response()->json(['message' => '已取消的訂閱不進入催繳流程。'], 422);
        }

        $oldestIssued = $subscription->invoices()
            ->where('status', 'issued')
            ->oldest('period_start')
            ->first();

        if ($oldestIssued === null) {
            return response()->json([
                'message' => '此訂閱目前沒有已開立未付(issued)的帳單;請先執行「模擬扣款失敗」產生欠費帳單。',
            ], 422);
        }

        $grace = (int) config('services.billing.dunning_grace_days', 7);
        $oldestIssued->update([
            'issued_at' => Carbon::now()->subDays($grace + 1),
        ]);

        $this->billing->evaluateDunning($subscription->refresh());

        AuditLogger::record('payment.mock_dunning_overdue', $subscription, [
            'invoice_id' => $oldestIssued->id,
            'grace_days' => $grace,
        ]);

        return response()->json([
            'scenario' => 'dunning_overdue',
            'message' => "已將帳單 #{$oldestIssued->id} 的開立時間快轉至寬限期({$grace} 天)之外並重評催繳,訂閱狀態已更新為 {$subscription->refresh()->status}。",
            'subscription' => $subscription->load('plan'),
            'invoice' => $oldestIssued->refresh(),
        ]);
    }

    private function simulateReplayLastWebhook(Subscription $subscription): JsonResponse
    {
        $tradeNos = PaymentTransaction::query()
            ->where('subscription_id', $subscription->id)
            ->pluck('merchant_trade_no');

        $lastEvent = PaymentWebhookEvent::query()
            ->where('gateway', MockPaymentGateway::CODE)
            ->whereIn('merchant_trade_no', $tradeNos)
            ->latest()
            ->first();

        if ($lastEvent === null) {
            return response()->json([
                'message' => '此訂閱尚未有任何假金流 Webhook 紀錄可供重放;請先完成一次結帳或模擬續扣。',
            ], 422);
        }

        $result = $this->webhookProcessor->process(MockPaymentGateway::CODE, $lastEvent->payload);

        return response()->json([
            'scenario' => 'replay_last_webhook',
            'message' => $result['message'],
            'replayed_event_id' => $lastEvent->event_id,
            'webhook_result' => $result,
        ]);
    }

    private function simulateTamperedSignature(Subscription $subscription): JsonResponse
    {
        $tx = PaymentTransaction::query()
            ->where('subscription_id', $subscription->id)
            ->latest()
            ->first();

        if ($tx === null) {
            return response()->json([
                'message' => '此訂閱尚未有任何金流交易紀錄;請先模擬一次續扣或結帳。',
            ], 422);
        }

        $payload = $this->gateways->mock()->buildSignedWebhookPayload(
            transaction: $tx,
            eventType: 'recurring.paid',
            paid: true,
        );
        // 故意在簽章後竄改金額,驗證 WebhookProcessor 會當場拒絕。
        $payload['TradeAmt'] = $tx->amount === '1.00' ? '2.00' : '1.00';

        try {
            $this->webhookProcessor->process(MockPaymentGateway::CODE, $payload);
        } catch (InvalidWebhookSignatureException $e) {
            return response()->json([
                'scenario' => 'tampered_signature',
                'rejected' => true,
                'message' => "竄改金額後的 Webhook 已被簽章驗證成功擋下({$e->getMessage()})。",
                'tampered_payload' => $payload,
            ]);
        }

        return response()->json(['message' => '非預期:竄改簽章未被拒絕。'], 500);
    }
}
