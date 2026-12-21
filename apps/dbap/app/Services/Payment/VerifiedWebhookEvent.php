<?php

namespace App\Services\Payment;

/**
 * 已通過簽章驗證的標準化金流 Webhook 事件。
 * 各閘道 Driver 負責驗簽並轉成本物件,下游 PaymentWebhookProcessor 不必關心各家欄位名。
 */
final readonly class VerifiedWebhookEvent
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $gateway,
        public string $eventId,
        public string $eventType,
        public string $merchantTradeNo,
        public ?string $gatewayTradeNo,
        public ?string $gatewaySubscriptionRef,
        public string $amount,
        public string $currency,
        public bool $paid,
        public ?string $failureReason,
        public array $raw,
        public ?string $cardBrand = null,
        public ?string $cardLast4 = null,
        public ?string $cardExp = null,
    ) {}
}
