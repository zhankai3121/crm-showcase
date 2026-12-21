<?php

namespace App\Services\Payment;

use App\Models\PaymentTransaction;

/**
 * 金流閘道統一契約(Strategy Pattern)。
 * 目前實作 MockPaymentGateway;未來接綠界(ECPay)/ 藍新(NewebPay)只需新增 Driver 並註冊於 PaymentGatewayManager。
 */
interface PaymentGatewayInterface
{
    /** 閘道代碼(mock / ecpay / newebpay)。 */
    public function code(): string;

    /** 建立結帳導向負載(含簽章欄位)。 */
    public function buildCheckout(PaymentTransaction $transaction, string $returnUrl, string $notifyUrl): CheckoutPayload;

    /**
     * 對參數計算簽章(如 CheckMacValue)。
     *
     * @param  array<string, scalar|null>  $params
     */
    public function sign(array $params): string;

    /**
     * 驗證參數簽章是否相符。
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifySignature(array $payload): bool;

    /**
     * 驗證 Webhook 簽章並解析為標準事件;簽章不符或必要欄位缺失時拋 InvalidWebhookSignatureException。
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws InvalidWebhookSignatureException
     */
    public function verifyWebhook(array $payload): VerifiedWebhookEvent;
}
