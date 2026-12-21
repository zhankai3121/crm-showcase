<?php

namespace App\Modules;

/**
 * 示範同步模組(無外部依賴):回傳輸入文字 + 字數計量。
 * 證明資料平面流程(資格 → 配額 → 計量 → 回報)可端到端跑;真模組照這個介面接外部 API。
 */
class EchoModule implements FeatureModule
{
    public function code(): string
    {
        return 'echo';
    }

    public function manifest(): array
    {
        return [
            'code' => 'echo',
            'name' => 'Echo (demo)',
            'version' => '1.0.0',
            'unit' => 'characters',
            'mode' => 'sync',
            'cost_weight' => 1.0,
            'input_schema' => [
                'type' => 'object',
                'properties' => ['text' => ['type' => 'string']],
                'required' => ['text'],
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => ['result' => ['type' => 'string']],
            ],
        ];
    }

    public function isSync(): bool
    {
        return true;
    }

    public function measure(array $input): int
    {
        return max(1, mb_strlen((string) ($input['text'] ?? '')));
    }

    public function handle(array $input): array
    {
        return ['result' => (string) ($input['text'] ?? '')];
    }
}
