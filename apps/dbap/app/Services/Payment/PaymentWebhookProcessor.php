<?php

namespace App\Services\Payment;

use App\Models\Invoice;
use App\Models\Member;
use App\Models\PaymentTransaction;
use App\Models\PaymentWebhookEvent;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\ActivityLogger;
use App\Services\AuditLogger;
use App\Services\BillingService;
use App\Services\EntitlementService;
use App\Services\NotificationService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * 金流 Webhook 核心處理管線(所有閘道共用:現在跑 mock,未來綠界 / 藍新直接復用)。
 *
 * 步驟:
 *   1. 交由對應 Driver 驗簽(CheckMacValue / TradeSha)
 *   2. 在交易內以 payment_webhook_events(gateway, event_id) 保證冪等
 *   3. 校驗金額與幣別(BigDecimal 精確比對,防竄改)
 *   4. 推進 payment_transactions / subscriptions / invoices 狀態
 *   5. 觸發假電子發票、BillingService::evaluateDunning()、Redis 快照刷新、稽核與會員通知
 */
class PaymentWebhookProcessor
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly BillingService $billing,
        private readonly EntitlementService $entitlements,
        private readonly MockEInvoiceService $einvoice,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *   status: 'processed'|'duplicate',
     *   event_id: string,
     *   event_type: string,
     *   transaction_id: int|null,
     *   subscription_id: int|null,
     *   invoice_id: int|null,
     *   einvoice_number: string|null,
     *   message: string
     * }
     *
     * @throws InvalidWebhookSignatureException
     */
    public function process(string $gatewayName, array $payload): array
    {
        $driver = $this->gateways->driver($gatewayName);

        try {
            $event = $driver->verifyWebhook($payload);
        } catch (InvalidWebhookSignatureException $e) {
            Log::warning('payment_webhook_signature_rejected', [
                'gateway' => $gatewayName,
                'reason' => $e->getMessage(),
                'merchant_trade_no' => is_scalar($payload['MerchantTradeNo'] ?? null) ? (string) $payload['MerchantTradeNo'] : null,
            ]);
            AuditLogger::record('payment.webhook_rejected', null, [
                'gateway' => $gatewayName,
                'reason' => $e->getMessage(),
                'merchant_trade_no' => is_scalar($payload['MerchantTradeNo'] ?? null) ? (string) $payload['MerchantTradeNo'] : null,
            ]);

            throw $e;
        }

        /** @var array{
         *   status: 'processed'|'duplicate',
         *   event_id: string,
         *   event_type: string,
         *   transaction: ?PaymentTransaction,
         *   subscription: ?Subscription,
         *   invoice: ?Invoice,
         *   member: ?Member,
         *   notify_event: ?string,
         *   notify_subject: ?string,
         *   notify_lines: list<string>,
         *   evaluate_dunning: bool,
         *   refresh_entitlements: bool,
         *   issue_einvoice: bool,
         *   message: string
         * } $outcome
         */
        $outcome = DB::transaction(function () use ($event): array {
            $existingEvent = PaymentWebhookEvent::query()
                ->where('gateway', $event->gateway)
                ->where('event_id', $event->eventId)
                ->lockForUpdate()
                ->first();

            if ($existingEvent !== null) {
                $tx = PaymentTransaction::where('merchant_trade_no', $event->merchantTradeNo)->first();

                return [
                    'status' => 'duplicate',
                    'event_id' => $event->eventId,
                    'event_type' => $event->eventType,
                    'transaction' => $tx,
                    'subscription' => $tx?->subscription,
                    'invoice' => $tx?->invoice,
                    'member' => null,
                    'notify_event' => null,
                    'notify_subject' => null,
                    'notify_lines' => [],
                    'evaluate_dunning' => false,
                    'refresh_entitlements' => false,
                    'issue_einvoice' => false,
                    'message' => '重複的 Webhook 事件已略過(冪等保護生效)。',
                ];
            }

            $tx = PaymentTransaction::query()
                ->where('merchant_trade_no', $event->merchantTradeNo)
                ->lockForUpdate()
                ->first();

            if ($tx === null) {
                throw new RuntimeException("找不到對應的交易單:{$event->merchantTradeNo}。");
            }

            // 金額與幣別嚴格核對(鐵則6:BigDecimal 精確比較,避免浮點或竄改)。
            if (BigDecimal::of($tx->amount)->compareTo(BigDecimal::of($event->amount)) !== 0
                || strtoupper($tx->currency) !== strtoupper($event->currency)) {
                throw new InvalidWebhookSignatureException('Webhook 金額或幣別與訂單不一致。');
            }

            $webhookRecord = PaymentWebhookEvent::create([
                'gateway' => $event->gateway,
                'event_id' => $event->eventId,
                'event_type' => $event->eventType,
                'merchant_trade_no' => $event->merchantTradeNo,
                'signature_valid' => true,
                'status' => 'processed',
                'payload' => $event->raw,
                'processed_at' => Carbon::now(),
            ]);

            return $this->applyEvent($tx, $event, $webhookRecord);
        });

        if ($outcome['status'] === 'duplicate') {
            return [
                'status' => 'duplicate',
                'event_id' => $outcome['event_id'],
                'event_type' => $outcome['event_type'],
                'transaction_id' => $outcome['transaction']?->id,
                'subscription_id' => $outcome['subscription']?->id,
                'invoice_id' => $outcome['invoice']?->id,
                'einvoice_number' => $outcome['invoice']?->einvoice_number,
                'message' => $outcome['message'],
            ];
        }

        // 交易提交後的副作用:假電子發票、催繳重評、Redis 快照刷新、非同步通知信。
        $invoice = $outcome['invoice'];
        $einvoiceNumber = $invoice?->einvoice_number;
        if ($outcome['issue_einvoice'] && $invoice !== null) {
            $einvoiceNumber = $this->einvoice->issueIfEnabled($invoice);
        }

        $subscription = $outcome['subscription'];
        if ($outcome['evaluate_dunning'] && $subscription !== null) {
            $this->billing->evaluateDunning($subscription->refresh());
        }

        if ($outcome['refresh_entitlements'] && $subscription !== null) {
            $this->entitlements->refreshSubscription($subscription->refresh());
        }

        if ($outcome['member'] !== null && $outcome['notify_event'] !== null && $outcome['notify_subject'] !== null) {
            $lines = $outcome['notify_lines'];
            if ($einvoiceNumber !== null && $outcome['issue_einvoice']) {
                $lines[] = "電子發票號碼:{$einvoiceNumber}";
            }
            NotificationService::notifyMember(
                $outcome['member'],
                $outcome['notify_event'],
                $outcome['notify_subject'],
                $lines,
                array_filter([
                    'transaction_id' => $outcome['transaction']?->id,
                    'subscription_id' => $subscription?->id,
                    'invoice_id' => $invoice?->id,
                ], static fn ($v) => $v !== null),
            );
        }

        return [
            'status' => 'processed',
            'event_id' => $outcome['event_id'],
            'event_type' => $outcome['event_type'],
            'transaction_id' => $outcome['transaction']?->id,
            'subscription_id' => $subscription?->id,
            'invoice_id' => $invoice?->id,
            'einvoice_number' => $einvoiceNumber,
            'message' => $outcome['message'],
        ];
    }

    /**
     * @return array{
     *   status: 'processed',
     *   event_id: string,
     *   event_type: string,
     *   transaction: PaymentTransaction,
     *   subscription: ?Subscription,
     *   invoice: ?Invoice,
     *   member: ?Member,
     *   notify_event: ?string,
     *   notify_subject: ?string,
     *   notify_lines: list<string>,
     *   evaluate_dunning: bool,
     *   refresh_entitlements: bool,
     *   issue_einvoice: bool,
     *   message: string
     * }
     */
    private function applyEvent(
        PaymentTransaction $tx,
        VerifiedWebhookEvent $event,
        PaymentWebhookEvent $webhookRecord,
    ): array {
        $member = $tx->member;

        // 定期定額取消事件(閘道端通知授權終止)
        if ($event->eventType === 'subscription.canceled') {
            $subscription = $tx->subscription;
            if ($subscription !== null && $subscription->status !== 'canceled') {
                $subscription->update([
                    'status' => 'canceled',
                    'canceled_at' => Carbon::now(),
                ]);
                AuditLogger::record('payment.subscription_canceled', $subscription, [
                    'webhook_event_id' => $webhookRecord->id,
                    'merchant_trade_no' => $tx->merchant_trade_no,
                ]);
                if ($member !== null) {
                    ActivityLogger::record($member, 'subscription', '金流定期定額已取消', [
                        'subscription_id' => $subscription->id,
                    ]);
                }
            }

            return [
                'status' => 'processed',
                'event_id' => $event->eventId,
                'event_type' => $event->eventType,
                'transaction' => $tx,
                'subscription' => $subscription,
                'invoice' => $tx->invoice,
                'member' => $member,
                'notify_event' => 'subscription.canceled',
                'notify_subject' => '您的訂閱已取消',
                'notify_lines' => ['您的定期定額訂閱已取消,系統不會再進行下期扣款。'],
                'evaluate_dunning' => false,
                'refresh_entitlements' => $subscription !== null,
                'issue_einvoice' => false,
                'message' => '訂閱已取消並刷新權益快照。',
            ];
        }

        // 付款失敗 / 取消事件
        if (! $event->paid || in_array($event->eventType, ['checkout.failed', 'recurring.failed'], true)) {
            $reason = $event->failureReason ?? '金流授權失敗';
            $tx->update([
                'status' => $event->eventType === 'checkout.canceled' ? 'canceled' : 'failed',
                'gateway_trade_no' => $tx->gateway_trade_no ?? $event->gatewayTradeNo,
                'failure_reason' => $reason,
            ]);

            AuditLogger::record("payment.{$event->eventType}", $tx, [
                'webhook_event_id' => $webhookRecord->id,
                'merchant_trade_no' => $tx->merchant_trade_no,
                'reason' => $reason,
            ]);

            if ($member !== null) {
                ActivityLogger::record($member, 'billing', "付款失敗({$tx->merchant_trade_no}):{$reason}", [
                    'transaction_id' => $tx->id,
                    'invoice_id' => $tx->invoice_id,
                ]);
            }

            $subscription = $tx->subscription;
            $invoice = $tx->invoice;

            return [
                'status' => 'processed',
                'event_id' => $event->eventId,
                'event_type' => $event->eventType,
                'transaction' => $tx,
                'subscription' => $subscription,
                'invoice' => $invoice,
                'member' => $member,
                'notify_event' => 'payment.failed',
                'notify_subject' => '付款未完成,請確認您的付款方式',
                'notify_lines' => [
                    "您的付款交易 {$tx->merchant_trade_no}(金額 {$tx->currency} {$tx->amount})未完成。",
                    "原因:{$reason}",
                    '請前往會員中心帳單頁重新付款,以免影響服務使用。',
                ],
                // 定期定額扣款失敗時帳單維持 issued → 觸發催繳(寬限內進 past_due)。
                'evaluate_dunning' => $tx->type === 'recurring' && $subscription !== null,
                'refresh_entitlements' => false,
                'issue_einvoice' => false,
                'message' => "交易失敗已記錄({$reason})。",
            ];
        }

        // 付款成功:若交易單已入帳,不重複改寫。
        if ($tx->status === 'paid') {
            return [
                'status' => 'processed',
                'event_id' => $event->eventId,
                'event_type' => $event->eventType,
                'transaction' => $tx,
                'subscription' => $tx->subscription,
                'invoice' => $tx->invoice,
                'member' => null,
                'notify_event' => null,
                'notify_subject' => null,
                'notify_lines' => [],
                'evaluate_dunning' => false,
                'refresh_entitlements' => false,
                'issue_einvoice' => false,
                'message' => '該筆交易已完成入帳。',
            ];
        }

        $now = Carbon::now();
        $tx->update([
            'status' => 'paid',
            'gateway_trade_no' => $event->gatewayTradeNo,
            'gateway_subscription_ref' => $event->gatewaySubscriptionRef ?? $tx->gateway_subscription_ref,
            'failure_reason' => null,
            'paid_at' => $now,
        ]);

        // 分支 1:新購訂閱結帳
        if ($tx->type === 'subscribe') {
            return $this->completeSubscriptionCheckout($tx, $event, $webhookRecord, $now);
        }

        // 分支 2:期中升級補差額(Proration)
        if ($tx->type === 'upgrade') {
            return $this->completeUpgradeCheckout($tx, $event, $webhookRecord, $now);
        }

        // 分支 3:更換綁定信用卡($0 驗證授權)
        if ($tx->type === 'card_update') {
            return $this->completeCardUpdate($tx, $event, $webhookRecord);
        }

        // 分支 4:補繳既有帳單(invoice_pay)或定期定額續扣(recurring)
        return $this->completeInvoicePayment($tx, $event, $webhookRecord, $now);
    }

    /**
     * @return array{
     *   status: 'processed',
     *   event_id: string,
     *   event_type: string,
     *   transaction: PaymentTransaction,
     *   subscription: Subscription,
     *   invoice: Invoice,
     *   member: ?Member,
     *   notify_event: string,
     *   notify_subject: string,
     *   notify_lines: list<string>,
     *   evaluate_dunning: bool,
     *   refresh_entitlements: bool,
     *   issue_einvoice: bool,
     *   message: string
     * }
     */
    private function completeSubscriptionCheckout(
        PaymentTransaction $tx,
        VerifiedWebhookEvent $event,
        PaymentWebhookEvent $webhookRecord,
        Carbon $now,
    ): array {
        $plan = Plan::findOrFail($tx->plan_id);
        $member = $tx->member;
        $periodStart = $now->copy();
        $periodEnd = $now->copy()->addMonth();

        // 若會員已有生效中訂閱(例如從方案 A 切換到方案 B),直接更新該訂閱方案並開啟新週期;
        // 否則新建一筆訂閱。
        $subscription = Subscription::query()
            ->where('member_id', $tx->member_id)
            ->whereIn('status', Subscription::LIVE_STATUSES)
            ->lockForUpdate()
            ->latest()
            ->first();

        if ($subscription !== null) {
            while (Invoice::where('subscription_id', $subscription->id)->where('period_start', $periodStart)->exists()) {
                $periodStart = $periodStart->copy()->addSecond();
                $periodEnd = $periodStart->copy()->addMonth();
            }

            $oldPlanId = $subscription->plan_id;
            $subscription->update([
                'plan_id' => $plan->id,
                'status' => 'active',
                'gateway' => $event->gateway,
                'gateway_subscription_ref' => $event->gatewaySubscriptionRef ?? $subscription->gateway_subscription_ref,
                'card_brand' => $event->cardBrand ?? $subscription->card_brand,
                'card_last4' => $event->cardLast4 ?? $subscription->card_last4,
                'card_exp' => $event->cardExp ?? $subscription->card_exp,
                'current_period_start' => $periodStart,
                'current_period_end' => $periodEnd,
                'canceled_at' => null,
                'cancel_at_period_end' => false,
                'scheduled_plan_id' => null,
                'delinquent_at' => null,
            ]);
            $summary = "線上結帳更換方案 #{$oldPlanId} → {$plan->name}({$tx->currency} {$tx->amount})";
        } else {
            $subscription = Subscription::create([
                'member_id' => $tx->member_id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'gateway' => $event->gateway,
                'gateway_subscription_ref' => $event->gatewaySubscriptionRef,
                'card_brand' => $event->cardBrand,
                'card_last4' => $event->cardLast4,
                'card_exp' => $event->cardExp,
                'current_period_start' => $periodStart,
                'current_period_end' => $periodEnd,
            ]);
            $summary = "線上結帳開通訂閱:{$plan->name}({$tx->currency} {$tx->amount})";
        }

        // 建立首期已付帳單(預付月費,超量為 0)。
        $invoice = Invoice::create([
            'subscription_id' => $subscription->id,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'flat_amount' => (string) BigDecimal::of($tx->amount)->toScale(2),
            'overage_amount' => '0.00',
            'total_amount' => (string) BigDecimal::of($tx->amount)->toScale(2),
            'currency' => $tx->currency,
            'status' => 'paid',
            'gateway_invoice_ref' => $event->gatewayTradeNo,
            'issued_at' => $now,
        ]);

        $tx->update([
            'subscription_id' => $subscription->id,
            'invoice_id' => $invoice->id,
        ]);

        AuditLogger::record('payment.subscription_activated', $subscription, [
            'webhook_event_id' => $webhookRecord->id,
            'transaction_id' => $tx->id,
            'invoice_id' => $invoice->id,
            'plan_id' => $plan->id,
            'gateway' => $event->gateway,
        ]);

        if ($member !== null) {
            ActivityLogger::record($member, 'subscription', $summary, [
                'subscription_id' => $subscription->id,
                'invoice_id' => $invoice->id,
                'transaction_id' => $tx->id,
            ]);
        }

        return [
            'status' => 'processed',
            'event_id' => $event->eventId,
            'event_type' => $event->eventType,
            'transaction' => $tx,
            'subscription' => $subscription,
            'invoice' => $invoice,
            'member' => $member,
            'notify_event' => 'subscription.activated',
            'notify_subject' => "訂閱已開通:{$plan->name}",
            'notify_lines' => [
                "感謝您訂閱 {$plan->name},付款已完成({$tx->currency} {$tx->amount})。",
                "本期服務期間:{$periodStart->toDateString()} ～ {$periodEnd->toDateString()}",
                "帳單編號:#{$invoice->id}",
            ],
            'evaluate_dunning' => false,
            'refresh_entitlements' => true,
            'issue_einvoice' => true,
            'message' => "付款成功,訂閱 #{$subscription->id} 已開通並入帳。",
        ];
    }

    /**
     * 期中升級補差額(Proration):保留原本 current_period_end,立即切換至新方案並刷新配額。
     *
     * @return array{
     *   status: 'processed',
     *   event_id: string,
     *   event_type: string,
     *   transaction: PaymentTransaction,
     *   subscription: Subscription,
     *   invoice: Invoice,
     *   member: ?Member,
     *   notify_event: string,
     *   notify_subject: string,
     *   notify_lines: list<string>,
     *   evaluate_dunning: bool,
     *   refresh_entitlements: bool,
     *   issue_einvoice: bool,
     *   message: string
     * }
     */
    private function completeUpgradeCheckout(
        PaymentTransaction $tx,
        VerifiedWebhookEvent $event,
        PaymentWebhookEvent $webhookRecord,
        Carbon $now,
    ): array {
        $plan = Plan::findOrFail($tx->plan_id);
        $subscription = Subscription::query()->lockForUpdate()->findOrFail($tx->subscription_id);
        $member = $tx->member;
        $oldPlanId = $subscription->plan_id;

        $subscription->update([
            'plan_id' => $plan->id,
            'scheduled_plan_id' => null,
            'cancel_at_period_end' => false,
            'gateway' => $event->gateway,
            'gateway_subscription_ref' => $event->gatewaySubscriptionRef ?? $subscription->gateway_subscription_ref,
            'card_brand' => $event->cardBrand ?? $subscription->card_brand,
            'card_last4' => $event->cardLast4 ?? $subscription->card_last4,
            'card_exp' => $event->cardExp ?? $subscription->card_exp,
        ]);

        // 差額帳單區間為 [now, current_period_end),避免與本期原始帳單 (sub_id, period_start) 撞鍵。
        $invoiceStart = $now->copy();
        while (Invoice::where('subscription_id', $subscription->id)->where('period_start', $invoiceStart)->exists()) {
            $invoiceStart = $invoiceStart->copy()->addSecond();
        }
        $invoiceEnd = $subscription->current_period_end->gt($invoiceStart)
            ? $subscription->current_period_end->copy()
            : $invoiceStart->copy()->addSecond();

        $amount = (string) BigDecimal::of($tx->amount)->toScale(2);
        $invoice = Invoice::create([
            'subscription_id' => $subscription->id,
            'period_start' => $invoiceStart,
            'period_end' => $invoiceEnd,
            'flat_amount' => $amount,
            'overage_amount' => '0.00',
            'total_amount' => $amount,
            'currency' => $tx->currency,
            'status' => 'paid',
            'gateway_invoice_ref' => $event->gatewayTradeNo,
            'issued_at' => $now,
        ]);

        $tx->update(['invoice_id' => $invoice->id]);

        AuditLogger::record('payment.subscription_upgraded', $subscription, [
            'webhook_event_id' => $webhookRecord->id,
            'transaction_id' => $tx->id,
            'invoice_id' => $invoice->id,
            'from_plan_id' => $oldPlanId,
            'to_plan_id' => $plan->id,
            'proration_amount' => $amount,
        ]);

        if ($member !== null) {
            ActivityLogger::record(
                $member,
                'subscription',
                "期中升級方案 #{$oldPlanId} → {$plan->name}(補差額 {$tx->currency} {$amount})",
                ['subscription_id' => $subscription->id, 'invoice_id' => $invoice->id],
            );
        }

        return [
            'status' => 'processed',
            'event_id' => $event->eventId,
            'event_type' => $event->eventType,
            'transaction' => $tx,
            'subscription' => $subscription,
            'invoice' => $invoice,
            'member' => $member,
            'notify_event' => 'subscription.upgraded',
            'notify_subject' => "方案已升級至 {$plan->name}",
            'notify_lines' => [
                "您的訂閱已即時升級為 {$plan->name},新配額已立即生效。",
                "本期剩餘天數補差額:{$tx->currency} {$amount}(帳單 #{$invoice->id})。",
            ],
            'evaluate_dunning' => false,
            'refresh_entitlements' => true,
            'issue_einvoice' => true,
            'message' => "升級成功,已補差額 {$tx->currency} {$amount} 並立即切換至 {$plan->name}。",
        ];
    }

    /**
     * 更換綁定付款卡片($0 授權驗證):不開帳單,僅更新訂閱上的卡片資訊。
     *
     * @return array{
     *   status: 'processed',
     *   event_id: string,
     *   event_type: string,
     *   transaction: PaymentTransaction,
     *   subscription: Subscription,
     *   invoice: ?Invoice,
     *   member: ?Member,
     *   notify_event: string,
     *   notify_subject: string,
     *   notify_lines: list<string>,
     *   evaluate_dunning: bool,
     *   refresh_entitlements: bool,
     *   issue_einvoice: bool,
     *   message: string
     * }
     */
    private function completeCardUpdate(
        PaymentTransaction $tx,
        VerifiedWebhookEvent $event,
        PaymentWebhookEvent $webhookRecord,
    ): array {
        $subscription = Subscription::query()->lockForUpdate()->findOrFail($tx->subscription_id);
        $member = $tx->member;

        $brand = $event->cardBrand ?? 'Visa';
        $last4 = $event->cardLast4 ?? '4242';
        $exp = $event->cardExp ?? '12/2029';

        $subscription->update([
            'gateway' => $event->gateway,
            'gateway_subscription_ref' => $event->gatewaySubscriptionRef ?? $subscription->gateway_subscription_ref,
            'card_brand' => $brand,
            'card_last4' => $last4,
            'card_exp' => $exp,
        ]);

        AuditLogger::record('payment.card_updated', $subscription, [
            'webhook_event_id' => $webhookRecord->id,
            'transaction_id' => $tx->id,
            'card_brand' => $brand,
            'card_last4' => $last4,
        ]);

        if ($member !== null) {
            ActivityLogger::record($member, 'billing', "更換付款方式:{$brand} •••• {$last4}(到期 {$exp})", [
                'subscription_id' => $subscription->id,
            ]);
        }

        return [
            'status' => 'processed',
            'event_id' => $event->eventId,
            'event_type' => $event->eventType,
            'transaction' => $tx,
            'subscription' => $subscription,
            'invoice' => null,
            'member' => $member,
            'notify_event' => 'payment.card_updated',
            'notify_subject' => '您的付款方式已更新',
            'notify_lines' => [
                "訂閱 #{$subscription->id} 的定期定額卡片已更新為 {$brand} •••• {$last4}(有效期限 {$exp})。",
            ],
            'evaluate_dunning' => false,
            'refresh_entitlements' => false,
            'issue_einvoice' => false,
            'message' => "付款卡片已更新為 {$brand} •••• {$last4}。",
        ];
    }

    /**
     * @return array{
     *   status: 'processed',
     *   event_id: string,
     *   event_type: string,
     *   transaction: PaymentTransaction,
     *   subscription: ?Subscription,
     *   invoice: ?Invoice,
     *   member: ?Member,
     *   notify_event: string,
     *   notify_subject: string,
     *   notify_lines: list<string>,
     *   evaluate_dunning: bool,
     *   refresh_entitlements: bool,
     *   issue_einvoice: bool,
     *   message: string
     * }
     */
    private function completeInvoicePayment(
        PaymentTransaction $tx,
        VerifiedWebhookEvent $event,
        PaymentWebhookEvent $webhookRecord,
        Carbon $now,
    ): array {
        $invoice = $tx->invoice_id !== null
            ? Invoice::query()->lockForUpdate()->find($tx->invoice_id)
            : null;
        $subscription = ($invoice !== null ? $invoice->subscription : null) ?? $tx->subscription;
        $member = $tx->member;

        if ($invoice !== null && $invoice->status !== 'paid') {
            $invoice->update([
                'status' => 'paid',
                'issued_at' => $invoice->issued_at ?? $now,
                'gateway_invoice_ref' => $event->gatewayTradeNo,
            ]);
        }

        $action = $tx->type === 'recurring' ? 'payment.recurring_paid' : 'payment.invoice_paid';
        AuditLogger::record($action, $invoice ?? $tx, [
            'webhook_event_id' => $webhookRecord->id,
            'transaction_id' => $tx->id,
            'invoice_id' => $invoice?->id,
            'gateway_trade_no' => $event->gatewayTradeNo,
        ]);

        if ($member !== null) {
            $label = $tx->type === 'recurring' ? '定期定額扣款成功' : '線上補繳帳單成功';
            ActivityLogger::record($member, 'billing', "{$label}(帳單 #{$invoice?->id},{$tx->currency} {$tx->amount})", [
                'transaction_id' => $tx->id,
                'invoice_id' => $invoice?->id,
            ]);
        }

        return [
            'status' => 'processed',
            'event_id' => $event->eventId,
            'event_type' => $event->eventType,
            'transaction' => $tx,
            'subscription' => $subscription,
            'invoice' => $invoice,
            'member' => $member,
            'notify_event' => 'invoice.paid',
            'notify_subject' => "帳單 #{$invoice?->id} 付款成功",
            'notify_lines' => [
                "您的帳單 #{$invoice?->id} 已完成付款({$tx->currency} {$tx->amount})。",
                "交易編號:{$event->gatewayTradeNo}",
            ],
            // 付款後觸發催繳評估:若先前因欠費被轉 past_due / suspended → 自動復權並刷新快照。
            'evaluate_dunning' => $subscription !== null,
            'refresh_entitlements' => $subscription !== null,
            'issue_einvoice' => $invoice !== null,
            'message' => "帳單 #{$invoice?->id} 付款成功並已入帳。",
        ];
    }
}
