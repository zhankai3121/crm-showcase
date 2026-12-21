<?php

namespace App\Http\Resources\Member;

use App\Models\ApiKey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 金鑰的安全欄位。key_hash 永遠不出現在任何回應裡(鐵則3)。
 *
 * @mixin ApiKey
 */
class ApiKeyResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'subscription_id' => $this->subscription_id,
            'name' => $this->name,
            'key_prefix' => $this->key_prefix,
            'status' => $this->status,
            'last_used_at' => $this->last_used_at,
            'expires_at' => $this->expires_at,
            'created_at' => $this->created_at,
        ];
    }
}
