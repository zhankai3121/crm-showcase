<?php

namespace Tests\Feature;

use App\Services\UsageReporter;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 用量回報的可靠性(P1-2)。usage_records 是計費的 source of truth:
 * 從 Redis 彈出後、dbap 確認收下前遺失的紀錄 = 少收的錢,而且沒有任何痕跡。
 *
 * 用真的 Redis(專案慣例),dbap 用 Http::fake 假裝。刻意切到獨立的 Redis DB:
 * flush() 會把佇列裡「現有的」紀錄也一起送出並移除,在開發用的 DB 上跑就等於吃掉真實待回報用量。
 */
class UsageReporterTest extends TestCase
{
    private const PENDING = 'usage:pending';

    private const PROCESSING = 'usage:processing';

    /** 開發 / 正式都用 REDIS_DB(預設 0);15 留給測試。 */
    private const TEST_DB = 15;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.redis.default.database' => self::TEST_DB]);
        Redis::purge('default');

        config(['services.internal.dbap_url' => 'http://dbap.test']);

        $this->queue()->del(self::PENDING);
        $this->queue()->del(self::PROCESSING);
    }

    protected function tearDown(): void
    {
        $this->queue()->del(self::PENDING);
        $this->queue()->del(self::PROCESSING);
        Redis::purge('default');

        parent::tearDown();
    }

    private function queue(): Connection
    {
        return Redis::connection();
    }

    /** @return array<string, mixed> */
    private function row(string $ref): array
    {
        return [
            'idempotency_key' => 'test-'.$ref,
            'api_key_id' => 1,
            'subscription_id' => 999003,
            'feature' => 'echo',
            'units' => 1,
            'status' => 'success',
            'external_ref' => $ref,
            'ip' => '127.0.0.1',
            'occurred_at' => now()->utc()->toIso8601ZuluString(),
        ];
    }

    private function push(string $list, string $ref): void
    {
        $this->queue()->rpush($list, json_encode($this->row($ref), JSON_UNESCAPED_SLASHES));
    }

    public function test_送達後兩個佇列都清空(): void
    {
        Http::fake(['*' => Http::response(['accepted' => 2, 'duplicated' => 0], 200)]);
        $this->push(self::PENDING, 'a');
        $this->push(self::PENDING, 'b');

        $this->assertSame(2, app(UsageReporter::class)->flush());

        $this->assertSame(0, (int) $this->queue()->llen(self::PENDING));
        $this->assertSame(0, (int) $this->queue()->llen(self::PROCESSING));
    }

    public function test_dbap_回錯誤時紀錄留在待送佇列(): void
    {
        Http::fake(['*' => Http::response([], 500)]);
        $this->push(self::PENDING, 'a');
        $this->push(self::PENDING, 'b');

        $this->assertSame(0, app(UsageReporter::class)->flush());

        // 沒送成功就一筆都不能少,而且要回到 pending(不能卡在 processing)。
        $this->assertSame(2, (int) $this->queue()->llen(self::PENDING));
        $this->assertSame(0, (int) $this->queue()->llen(self::PROCESSING));
    }

    public function test_上一輪被中斷殘留的紀錄會自己補送(): void
    {
        // 模擬「搬進 processing 之後、HTTP 成功之前被殺」:紀錄還在 processing。
        Http::fake(['*' => Http::response(['accepted' => 3], 200)]);
        $this->push(self::PROCESSING, 'x');
        $this->push(self::PROCESSING, 'y');
        $this->push(self::PROCESSING, 'z');

        $this->assertSame(3, app(UsageReporter::class)->flush());

        $this->assertSame(0, (int) $this->queue()->llen(self::PENDING));
        $this->assertSame(0, (int) $this->queue()->llen(self::PROCESSING));
        Http::assertSent(fn ($request) => count($request['records']) === 3);
    }

    public function test_回報順序維持先進先出(): void
    {
        Http::fake(['*' => Http::response(['accepted' => 2], 200)]);
        $this->push(self::PENDING, 'first');
        $this->push(self::PENDING, 'second');

        app(UsageReporter::class)->flush();

        Http::assertSent(fn ($request) => $request['records'][0]['external_ref'] === 'first'
            && $request['records'][1]['external_ref'] === 'second');
    }
}
