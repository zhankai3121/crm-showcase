<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 把 api 的錯誤回報給 dbap 的統一報錯入口(POST /internal/report,X-Internal-Token)。
 * 鐵則 §2:api 不直接讀 system_settings / 不自己送 Discord — 交由 dbap 掌管開關 + 節流 + 送出。
 * 非同步(queue),不阻塞請求;報錯管道自己壞掉一律靜默。
 *
 * @phpstan-type Ctx array<string, mixed>
 */
class SendErrorReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;   // 報錯丟失可接受,不重試以免堆積

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        private readonly string $level,
        private readonly string $message,
        private readonly array $context = [],
    ) {}

    public function handle(): void
    {
        $base = rtrim((string) config('services.internal.dbap_url'), '/');
        $token = (string) config('services.internal.token');
        if ($base === '' || $token === '') {
            return;
        }

        try {
            Http::timeout(5)
                ->withHeaders(['X-Internal-Token' => $token])
                ->acceptJson()
                ->post($base.'/internal/report', [
                    'source' => 'api',
                    'level' => $this->level,
                    'message' => $this->message,
                    'context' => $this->context,
                ]);
        } catch (Throwable) {
            // 靜默:報錯管道壞掉不能再炸。
        }
    }
}
