<?php

namespace App\Services;

use Illuminate\Support\Facades\Redis;

/**
 * 非同步工作狀態(api 自己的 Redis,非共享契約 key)。GET /v1/jobs/{id} 讀這裡。
 */
class JobStore
{
    private const TTL = 86400;   // 1 天

    private function key(string $id): string
    {
        return "job:{$id}";
    }

    /** @param array<string,mixed> $state */
    public function put(string $id, array $state): void
    {
        Redis::connection()->setex($this->key($id), self::TTL, json_encode($state, JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string,mixed>|null */
    public function get(string $id): ?array
    {
        $raw = Redis::connection()->get($this->key($id));
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
