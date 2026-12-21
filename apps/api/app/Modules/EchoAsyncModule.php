<?php

namespace App\Modules;

/**
 * 示範非同步模組:入 queue,job 完成後存結果。證明 202 + job 輪詢 + 完成後計量的慢功能路徑。
 */
class EchoAsyncModule implements FeatureModule
{
    public function code(): string
    {
        return 'echo_async';
    }

    public function manifest(): array
    {
        return [
            'code' => 'echo_async',
            'name' => 'Echo async (demo)',
            'version' => '1.0.0',
            'unit' => 'requests',
            'mode' => 'async',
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
        return false;
    }

    public function measure(array $input): int
    {
        return 1;
    }

    public function handle(array $input): array
    {
        return ['result' => strrev((string) ($input['text'] ?? ''))];
    }
}
