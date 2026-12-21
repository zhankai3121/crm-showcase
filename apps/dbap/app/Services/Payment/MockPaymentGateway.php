<?php

namespace App\Services\Payment;

use App\Models\PaymentTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * 假金流閘道 Driver(仿綠界 CheckMacValue 結構)。
 *
 * - 簽章走真實 HMAC-SHA256(key 字典序排序 + canonical query + hash_equals 比對)
 * - 必須 PAYMENT_MOCK_ENABLED=true 才會啟用
 * - 未來接綠界 / 藍新時新增對應 Driver,上層結帳與 Webhook 管線無須改寫
 */
class MockPaymentGateway implements PaymentGatewayInterface
{
    public const CODE = 'mock';

    public static function isEnabled(): bool
    {
        return (bool) config('payment.mock.enabled', false);
    }

    public function code(): string
    {
        return self::CODE;
    }

    public function buildCheckout(PaymentTransaction $transaction, string $returnUrl, string $notifyUrl): CheckoutPayload
    {
        $plan = $transaction->plan;
        $planLabel = $plan !== null ? $plan->name : "#{$transaction->plan_id}";

        $desc = match ($transaction->type) {
            'subscribe' => "訂閱方案:{$planLabel}",
            'upgrade' => "升級方案補差額:{$planLabel}",
            'card_update' => "更換定期定額付款卡片(訂閱 #{$transaction->subscription_id})",
            'invoice_pay' => "補繳帳單 #{$transaction->invoice_id}",
            default => "定期定額扣款 #{$transaction->subscription_id}",
        };

        $fields = [
            'MerchantID' => 'MOCK_MERCHANT',
            'MerchantTradeNo' => $transaction->merchant_trade_no,
            'MerchantTradeDate' => Carbon::now()->format('Y/m/d H:i:s'),
            'PaymentType' => 'aio',
            'TotalAmount' => (string) $transaction->amount,
            'Currency' => $transaction->currency,
            'TradeDesc' => $desc,
            'TransactionType' => $transaction->type,
            'ReturnURL' => $returnUrl,
            'NotifyURL' => $notifyUrl,
            'EncryptType' => '1',
        ];

        $fields['CheckMacValue'] = $this->sign($fields);

        return new CheckoutPayload(
            gateway: self::CODE,
            method: 'POST',
            actionUrl: "/mock-checkout/{$transaction->merchant_trade_no}",
            fields: $fields,
        );
    }

    /**
     * @param  array<string, scalar|null>  $params
     */
    public function sign(array $params): string
    {
        $filtered = [];
        foreach ($params as $key => $value) {
            if ($key === 'CheckMacValue' || $value === null || $value === '') {
                continue;
            }
            $filtered[(string) $key] = (string) $value;
        }

        ksort($filtered, SORT_STRING);
        $canonical = http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);

        return strtoupper(hash_hmac('sha256', $canonical, $this->secret()));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifySignature(array $payload): bool
    {
        $incoming = $payload['CheckMacValue'] ?? null;
        if (! is_string($incoming) || $incoming === '') {
            return false;
        }

        $scalar = [];
        foreach ($payload as $key => $value) {
            if ($key === 'CheckMacValue' || $value === null || $value === '') {
                continue;
            }
            if (! is_scalar($value)) {
                return false;
            }
            $scalar[(string) $key] = $value;
        }

        return hash_equals($this->sign($scalar), strtoupper($incoming));
    }

    /**
     * 產生一包已簽章的標準 Mock Webhook Payload(供假收銀台、後台模擬器與測試使用)。
     *
     * @return array<string, string>
     */
    public function buildSignedWebhookPayload(
        PaymentTransaction $transaction,
        string $eventType,
        bool $paid,
        ?string $failureReason = null,
        ?string $eventId = null,
        ?string $gatewayTradeNo = null,
        ?string $subscriptionRef = null,
        ?string $cardBrand = null,
        ?string $cardLast4 = null,
        ?string $cardExp = null,
    ): array {
        $eventId ??= 'evt_mock_'.Str::ulid()->toBase32();
        $gatewayTradeNo ??= 'MOCKTRD'.Carbon::now()->format('YmdHis').strtoupper(Str::random(6));
        $existingSubRef = null;
        if ($transaction->relationLoaded('subscription') || $transaction->exists) {
            $sub = $transaction->subscription;
            $existingSubRef = $sub !== null ? $sub->gateway_subscription_ref : null;
        }
        $subscriptionRef ??= $transaction->gateway_subscription_ref
            ?? $existingSubRef
            ?? ($transaction->type === 'subscribe' ? 'MOCKSUB_'.strtoupper(Str::random(12)) : '');

        $payload = [
            'MerchantID' => 'MOCK_MERCHANT',
            'EventID' => $eventId,
            'EventType' => $eventType,
            'MerchantTradeNo' => $transaction->merchant_trade_no,
            'TradeNo' => $gatewayTradeNo,
            'SubscriptionRef' => $subscriptionRef,
            'TradeAmt' => (string) $transaction->amount,
            'Currency' => $transaction->currency,
            'RtnCode' => $paid ? '1' : '0',
            'RtnMsg' => $paid ? 'Succeeded' : ($failureReason ?? '交易授權失敗'),
            'CardBrand' => $cardBrand ?? ($paid ? 'Visa' : ''),
            'CardLast4' => $cardLast4 ?? ($paid ? '4242' : ''),
            'CardExp' => $cardExp ?? ($paid ? '12/2029' : ''),
            'SimulateTime' => Carbon::now()->toIso8601ZuluString(),
        ];

        $payload['CheckMacValue'] = $this->sign($payload);

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifyWebhook(array $payload): VerifiedWebhookEvent
    {
        if (! $this->verifySignature($payload)) {
            throw new InvalidWebhookSignatureException('CheckMacValue 簽章驗證失敗。');
        }

        $eventId = $this->requireString($payload, 'EventID');
        $eventType = $this->requireString($payload, 'EventType');
        $merchantTradeNo = $this->requireString($payload, 'MerchantTradeNo');
        $amount = $this->requireString($payload, 'TradeAmt');
        $currency = $this->requireString($payload, 'Currency');

        if (! is_numeric($amount)) {
            throw new InvalidWebhookSignatureException('Webhook 金額格式不合法。');
        }

        $rtnCode = is_scalar($payload['RtnCode'] ?? null) ? (string) $payload['RtnCode'] : '0';
        $rtnMsg = is_scalar($payload['RtnMsg'] ?? null) ? (string) $payload['RtnMsg'] : '';
        $tradeNo = is_scalar($payload['TradeNo'] ?? null) && (string) $payload['TradeNo'] !== ''
            ? (string) $payload['TradeNo']
            : null;
        $subRef = is_scalar($payload['SubscriptionRef'] ?? null) && (string) $payload['SubscriptionRef'] !== ''
            ? (string) $payload['SubscriptionRef']
            : null;

        $paid = $rtnCode === '1';

        $cardBrand = is_scalar($payload['CardBrand'] ?? null) && (string) $payload['CardBrand'] !== ''
            ? substr((string) $payload['CardBrand'], 0, 32)
            : null;
        $cardLast4 = is_scalar($payload['CardLast4'] ?? null) && preg_match('/^\d{4}$/', (string) $payload['CardLast4']) === 1
            ? (string) $payload['CardLast4']
            : null;
        $cardExp = is_scalar($payload['CardExp'] ?? null) && (string) $payload['CardExp'] !== ''
            ? substr((string) $payload['CardExp'], 0, 7)
            : null;

        return new VerifiedWebhookEvent(
            gateway: self::CODE,
            eventId: $eventId,
            eventType: $eventType,
            merchantTradeNo: $merchantTradeNo,
            gatewayTradeNo: $tradeNo,
            gatewaySubscriptionRef: $subRef,
            amount: $amount,
            currency: $currency,
            paid: $paid,
            failureReason: $paid ? null : ($rtnMsg !== '' ? $rtnMsg : '付款失敗'),
            raw: $payload,
            cardBrand: $cardBrand,
            cardLast4: $cardLast4,
            cardExp: $cardExp,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function requireString(array $payload, string $field): string
    {
        $value = $payload[$field] ?? null;
        if (! is_scalar($value) || trim((string) $value) === '') {
            throw new InvalidWebhookSignatureException("Webhook 缺少必要欄位:{$field}。");
        }

        return (string) $value;
    }

    private function secret(): string
    {
        $configured = (string) config('payment.mock.secret', '');
        if ($configured !== '') {
            return $configured;
        }

        // 未單獨設定 PAYMENT_MOCK_SECRET 時,由 APP_KEY 衍生獨立簽章密鑰。
        return hash_hmac('sha256', 'crm-mock-payment-gateway', (string) config('app.key', 'dev-fallback-key'));
    }
}
