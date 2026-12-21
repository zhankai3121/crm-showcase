<?php

namespace App\Services\Payment;

use InvalidArgumentException;

/**
 * 金流 Driver 工廠。未來接綠界 / 藍新時在此註冊對應 Driver。
 */
class PaymentGatewayManager
{
    public function __construct(private readonly MockPaymentGateway $mock) {}

    public function driver(?string $gateway = null): PaymentGatewayInterface
    {
        $name = $gateway ?? (string) config('payment.default', MockPaymentGateway::CODE);

        return match ($name) {
            MockPaymentGateway::CODE => $this->mock,
            default => throw new InvalidArgumentException("不支援的金流閘道:{$name}。"),
        };
    }

    public function mock(): MockPaymentGateway
    {
        return $this->mock;
    }
}
