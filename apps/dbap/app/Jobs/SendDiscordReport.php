<?php

namespace App\Jobs;

use App\Services\DiscordReporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * 非同步送一則報錯到 Discord(不阻塞主請求)。
 * 撞 Discord rate limit(429)時讀 Retry-After 退避重送;其他失敗就放棄(報錯管道不可無限迴圈)。
 *
 * @phpstan-type Ctx array<string, mixed>
 */
class SendDiscordReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** 撞 429 最多重試幾次,之後放棄。 */
    public int $tries = 5;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        private readonly string $url,
        private readonly string $source,
        private readonly string $level,
        private readonly string $message,
        private readonly array $context = [],
    ) {}

    public function handle(): void
    {
        try {
            $res = DiscordReporter::deliver($this->url, $this->source, $this->level, $this->message, $this->context);
        } catch (Throwable) {
            return;   // 連線層失敗:靜默放棄,別讓報錯把自己炸掉
        }

        // 429:Discord 限流。讀 Retry-After(秒)退避重送。
        if ($res->status() === 429) {
            $retryAfter = (int) ($res->header('Retry-After') ?: 2);
            $this->release(max(1, min($retryAfter, 60)));
        }
        // 其他非 2xx:放棄(不重試,避免壞訊息一直重送)。
    }
}
