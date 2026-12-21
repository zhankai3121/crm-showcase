<?php

namespace App\Http\Resources\Member;

use App\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 會員看得到的訂閱欄位。刻意不含 gateway / gateway_subscription_ref / delinquent_at——
 * 那是內部金流與催繳狀態,對會員無意義,外洩只會多給攻擊者一份情報。
 *
 * @mixin Subscription
 */
class SubscriptionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'current_period_start' => $this->current_period_start,
            'current_period_end' => $this->current_period_end,
            'canceled_at' => $this->canceled_at,
            'cancel_at_period_end' => (bool) $this->cancel_at_period_end,
            'card_brand' => $this->card_brand,
            'card_last4' => $this->card_last4,
            'card_exp' => $this->card_exp,
            'plan' => PlanResource::make($this->whenLoaded('plan')),
            'scheduled_plan' => PlanResource::make($this->whenLoaded('scheduledPlan')),
        ];
    }
}
