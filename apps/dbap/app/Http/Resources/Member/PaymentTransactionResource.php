<?php

namespace App\Http\Resources\Member;

use App\Models\PaymentTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 會員看得到的金流結帳單白名單(不含內部 meta / 敏感細節)。
 *
 * @mixin PaymentTransaction
 */
class PaymentTransactionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'merchant_trade_no' => $this->merchant_trade_no,
            'gateway' => $this->gateway,
            'type' => $this->type,
            'status' => $this->status,
            'plan_id' => $this->plan_id,
            'subscription_id' => $this->subscription_id,
            'invoice_id' => $this->invoice_id,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'gateway_trade_no' => $this->gateway_trade_no,
            'failure_reason' => $this->failure_reason,
            'paid_at' => $this->paid_at,
            'created_at' => $this->created_at,
            'plan' => PlanResource::make($this->whenLoaded('plan')),
            'invoice' => InvoiceResource::make($this->whenLoaded('invoice')),
        ];
    }
}
