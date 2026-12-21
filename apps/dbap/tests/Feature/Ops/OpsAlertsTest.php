<?php

namespace Tests\Feature\Ops;

use App\Jobs\SendDiscordReport;
use App\Models\SystemSetting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * 「壞掉時會叫」(D1)。沒有告警的排程 / 佇列,壞了只會在月底對帳時才被發現。
 */
class OpsAlertsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::set('discord_webhook_url', 'https://discord.com/api/webhooks/1/test');
        SystemSetting::set('report_enabled_dbap', true);
        SystemSetting::set('report_min_level', 'error');
    }

    private function failJob(string $displayName): void
    {
        $job = new SyncJob($this->app, (string) json_encode(['displayName' => $displayName, 'job' => 'x', 'data' => []]), 'redis', 'default');
        event(new JobFailed('redis', $job, new RuntimeException('boom '.$displayName)));
    }

    public function test_queue_job_失敗會推報錯頻道(): void
    {
        Bus::fake([SendDiscordReport::class]);

        $this->failJob('App\\Jobs\\SendMemberNotification');

        Bus::assertDispatched(SendDiscordReport::class);
    }

    public function test_報錯_job_自己失敗不會再回報_避免迴圈(): void
    {
        Bus::fake([SendDiscordReport::class]);

        $this->failJob(SendDiscordReport::class);

        Bus::assertNotDispatched(SendDiscordReport::class);
    }

    public function test_排程器心跳會打設定的網址(): void
    {
        config(['services.heartbeat.scheduler_url' => 'https://hc.example.test/ping/abc']);
        Http::fake();

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => $e instanceof CallbackEvent && $e->description === 'scheduler-heartbeat');
        $this->assertNotNull($event, '排程裡找不到 scheduler-heartbeat');
        $event->run($this->app);

        Http::assertSent(fn ($request) => $request->url() === 'https://hc.example.test/ping/abc');
    }
}
