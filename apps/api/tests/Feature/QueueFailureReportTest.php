<?php

namespace Tests\Feature;

use App\Jobs\SendErrorReport;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Bus;
use RuntimeException;
use Tests\TestCase;

/** api 的 queue job 失敗(例如 async 功能的外部服務掛掉)要回報到 dbap 的報錯入口(D1)。 */
class QueueFailureReportTest extends TestCase
{
    private function failJob(string $displayName): void
    {
        $job = new SyncJob($this->app, (string) json_encode(['displayName' => $displayName, 'job' => 'x', 'data' => []]), 'redis', 'default');
        event(new JobFailed('redis', $job, new RuntimeException('boom')));
    }

    public function test_job_失敗會回報(): void
    {
        Bus::fake([SendErrorReport::class]);

        $this->failJob('App\\Jobs\\RunAsyncFeature');

        Bus::assertDispatched(SendErrorReport::class);
    }

    public function test_報錯_job_自己失敗不回報(): void
    {
        Bus::fake([SendErrorReport::class]);

        $this->failJob(SendErrorReport::class);

        Bus::assertNotDispatched(SendErrorReport::class);
    }
}
