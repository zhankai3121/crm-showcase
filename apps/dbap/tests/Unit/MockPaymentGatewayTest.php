<?php

namespace Tests\Unit;

use App\Models\PaymentTransaction;
use App\Services\Payment\InvalidWebhookSignatureException;
use App\Services\Payment\MockPaymentGateway;
use PHPUnit\Framework\TestCase as BasePhpUnitTestCase;

/**
 * 假金流 HMAC-SHA256 簽章與驗簽純單元測試(不依賴 DB)。
 */
class MockPaymentGatewayTest extends BasePhpUnitTestCase
{
    private MockPaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new class extends MockPaymentGateway
        {
            public function sign(array $params): string
            {
                $filtered = [];
                foreach ($params as $key => $value) {
                    if ($key === 'CheckMacValue' || $value === null) {
                        continue;
                    }
                    $filtered[(string) $key] = (string) $value;
                }
                ksort($filtered, SORT_STRING);
                $canonical = http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);

                return strtoupper(hash_hmac('sha256', $canonical, 'unit-test-secret'));
            }
        };
    }

    public function test_簽章不依賴欄位順序且可通過驗簽(): void
    {
        $a = ['TotalAmount' => '1000.00', 'MerchantTradeNo' => 'TXN001', 'Currency' => 'TWD'];
        $b = ['Currency' => 'TWD', 'MerchantTradeNo' => 'TXN001', 'TotalAmount' => '1000.00'];

        $sigA = $this->gateway->sign($a);
        $sigB = $this->gateway->sign($b);

        $this->assertSame($sigA, $sigB);
        $this->assertTrue($this->gateway->verifySignature([...$b, 'CheckMacValue' => $sigA]));
    }

    public function test_竄改金額後驗簽立即失敗(): void
    {
        $tx = new PaymentTransaction([
            'merchant_trade_no' => 'TXN_UNIT_01',
            'type' => 'subscribe',
            'amount' => '1200.00',
            'currency' => 'TWD',
        ]);

        $payload = $this->gateway->buildSignedWebhookPayload($tx, 'checkout.paid', true);
        $event = $this->gateway->verifyWebhook($payload);

        $this->assertTrue($event->paid);
        $this->assertSame('TXN_UNIT_01', $event->merchantTradeNo);
        $this->assertSame('1200.00', $event->amount);

        // 簽章後竄改金額 → 必須拒絕。
        $payload['TradeAmt'] = '1.00';
        $this->expectException(InvalidWebhookSignatureException::class);
        $this->gateway->verifyWebhook($payload);
    }

    public function test_缺少必要欄位時驗簽失敗(): void
    {
        $payload = [
            'EventID' => 'evt_1',
            'EventType' => 'checkout.paid',
            // 故意缺 MerchantTradeNo
            'TradeAmt' => '500.00',
            'Currency' => 'TWD',
            'RtnCode' => '1',
        ];
        $payload['CheckMacValue'] = $this->gateway->sign($payload);

        $this->expectException(InvalidWebhookSignatureException::class);
        $this->gateway->verifyWebhook($payload);
    }
}
