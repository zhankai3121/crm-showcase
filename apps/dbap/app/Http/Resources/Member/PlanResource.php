<?php

namespace App\Http\Resources\Member;

use App\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Plan
 */
class PlanResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'price_monthly' => $this->price_monthly,
            'currency' => $this->currency,
            'quotas' => $this->whenLoaded('planFeatureQuotas', function () {
                return $this->planFeatureQuotas->map(function ($q) {
                    $feature = $q->feature;
                    $manifest = $feature !== null ? $feature->manifest : null;
                    $featureDesc = is_array($manifest) && isset($manifest['description']) && is_string($manifest['description'])
                        ? $manifest['description']
                        : null;

                    return [
                        'feature_code' => $feature !== null ? $feature->code : null,
                        'feature_name' => $feature !== null ? $feature->name : null,
                        'feature_description' => $featureDesc,
                        'unit' => $feature !== null ? $feature->unit : null,
                        'included_quota' => $q->included_quota,
                        'overage_allowed' => $q->overage_unit_price !== null,
                        'overage_unit_price' => $q->overage_unit_price,
                        'overage_block_size' => $q->overage_block_size,
                        'overage_cap' => $q->overage_cap,
                        'rate_limit_per_min' => $q->rate_limit_per_min,
                    ];
                })->values()->all();
            }),
        ];
    }
}
