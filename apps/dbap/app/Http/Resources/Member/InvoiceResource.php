<?php

namespace App\Http\Resources\Member;

use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Invoice
 */
class InvoiceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'subscription_id' => $this->subscription_id,
            'period_start' => $this->period_start,
            'period_end' => $this->period_end,
            'flat_amount' => $this->flat_amount,
            'overage_amount' => $this->overage_amount,
            'total_amount' => $this->total_amount,
            'refunded_amount' => $this->refunded_amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'einvoice_number' => $this->einvoice_number,
            'einvoice_status' => $this->einvoice_status,
            'einvoice_allowance_number' => $this->einvoice_allowance_number,
            'issued_at' => $this->issued_at,
            'refunded_at' => $this->refunded_at,
            'refund_reason' => $this->refund_reason,
        ];
    }
}
