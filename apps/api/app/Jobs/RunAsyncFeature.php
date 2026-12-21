<?php

namespace App\Jobs;

use App\Modules\ModuleRegistry;
use App\Services\JobStore;
use App\Services\UsageMeter;
use App\Services\UsageReporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 慢功能:queue 跑模組 → 存結果 → 成功才計量 + 回報用量(CONTRACTS §2.1 步驟 5–6)。
 */
class RunAsyncFeature implements ShouldQueue
{
    use Queueable;

    /** @param array<string,mixed> $input */
    public function __construct(
        public string $jobId,
        public string $feature,
        public array $input,
        public int $apiKeyId,
        public int $subscriptionId,
        public string $periodStart,
        public string $periodEnd,
        public int $units,
        public ?string $ip = null,
    ) {}

    public function handle(ModuleRegistry $registry, JobStore $jobs, UsageMeter $meter, UsageReporter $reporter): void
    {
        // 用量已於 FeatureController 派工前原子預留(M4)。此處成功即維持預留,失敗則回退。
        $module = $registry->find($this->feature);
        if ($module === null) {
            $meter->release($this->subscriptionId, $this->feature, $this->periodStart, $this->units);
            $jobs->put($this->jobId, ['status' => 'failed', 'error' => 'feature_unknown', 'api_key_id' => $this->apiKeyId]);

            return;
        }

        try {
            $result = $module->handle($this->input);

            $reporter->record($this->apiKeyId, $this->subscriptionId, $this->feature, $this->units, 'success', $this->jobId, $this->ip);

            $jobs->put($this->jobId, ['status' => 'done', 'result' => $result, 'api_key_id' => $this->apiKeyId]);
        } catch (Throwable $e) {
            // 失敗預設不計費:回退預留(不佔本期配額),但留紀錄(status=failed)。
            $meter->release($this->subscriptionId, $this->feature, $this->periodStart, $this->units);
            $reporter->record($this->apiKeyId, $this->subscriptionId, $this->feature, $this->units, 'failed', $this->jobId, $this->ip);
            // 例外訊息不回給訂閱戶(BE-43):外部服務的錯誤常帶著內部網址、上游金鑰片段、堆疊。
            // 客戶拿到穩定代碼 + job_id;真正原因進 log 與報錯頻道,客服憑 job_id 查。
            report($e);
            $jobs->put($this->jobId, ['status' => 'failed', 'error' => 'feature_failed', 'api_key_id' => $this->apiKeyId]);
        }
    }
}
