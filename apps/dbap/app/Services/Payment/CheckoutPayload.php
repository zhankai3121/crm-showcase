<?php

namespace App\Services\Payment;

/**
 * 結帳表單 / 導向負載(仿綠界 / 藍新 CheckMacValue 結構)。
 * 前端可原樣顯示或送出表單至收銀台;未來接真金流時結構不變。
 */
final readonly class CheckoutPayload
{
    /**
     * @param  array<string, string>  $fields
     */
    public function __construct(
        public string $gateway,
        public string $method,
        public string $actionUrl,
        public array $fields,
    ) {}

    /** @return array{gateway: string, method: string, action_url: string, fields: array<string, string>} */
    public function toArray(): array
    {
        return [
            'gateway' => $this->gateway,
            'method' => $this->method,
            'action_url' => $this->actionUrl,
            'fields' => $this->fields,
        ];
    }
}
