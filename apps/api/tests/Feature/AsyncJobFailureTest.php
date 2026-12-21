<?php

namespace Tests\Feature;

use App\Jobs\RunAsyncFeature;
use App\Jobs\SendErrorReport;
use App\Modules\FeatureModule;
use App\Modules\ModuleRegistry;
use App\Services\JobStore;
use App\Services\UsageMeter;
use App\Services\UsageReporter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\TestCase;

/**
 * 非同步功能失敗時,回給訂閱戶的是穩定代碼,不是例外訊息原文(BE-43)。
 * 外部服務的錯誤訊息常夾帶內部網址、上游金鑰片段——那些只能進 log。
 */
class AsyncJobFailureTest extends TestCase
{
    /** 刻意切到獨立的 Redis DB:失敗路徑會推一筆用量進待回報佇列,不能混進開發資料。 */
    private const TEST_DB = 15;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.redis.default.database' => self::TEST_DB]);
        Redis::purge('default');
    }

    protected function tearDown(): void
    {
        Redis::connection()->del('usage:pending');
        Redis::connection()->del('job:job-failure-test');
        Redis::purge('default');
        parent::tearDown();
    }

    public function test_失敗的工作只回穩定代碼_不洩漏例外訊息(): void
    {
        // 真正的原因要進報錯管道(不打真的 dbap)。
        Bus::fake([SendErrorReport::class]);

        $registry = new class extends ModuleRegistry
        {
            public function find(string $code): ?FeatureModule
            {
                return new class implements FeatureModule
                {
                    public function code(): string
                    {
                        return 'boom';
                    }

                    public function manifest(): array
                    {
                        return [];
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
                        throw new RuntimeException('upstream https://internal.vendor.local/v2?token=sk-upstream-secret timed out');
                    }
                };
            }
        };

        $jobs = app(JobStore::class);
        (new RunAsyncFeature('job-failure-test', 'boom', [], 1, 999004, '2026-09-01T00:00:00Z', '2026-10-01T00:00:00Z', 1))
            ->handle($registry, $jobs, app(UsageMeter::class), app(UsageReporter::class));

        $state = $jobs->get('job-failure-test');
        $this->assertSame('failed', $state['status'] ?? null);
        $this->assertSame('feature_failed', $state['error'] ?? null);
        $this->assertStringNotContainsString('sk-upstream-secret', (string) json_encode($state));
        Bus::assertDispatched(SendErrorReport::class);
    }
}
