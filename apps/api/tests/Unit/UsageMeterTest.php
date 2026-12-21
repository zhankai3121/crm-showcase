<?php

namespace Tests\Unit;

use App\Services\UsageMeter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 計數與 rate limit 的 TTL(P1-3)。用真的 Redis——要驗的就是「key 上到底有沒有 TTL」。
 *
 * 重點不是數字對不對,而是沒有 TTL 的後果:`rl:*` 的計數只增不減,一旦漏設 TTL,
 * 那支金鑰的那個功能就**永久被限流**,只能人工進 Redis 刪 key 才解。
 */
class UsageMeterTest extends TestCase
{
    /** 刻意用不會撞到開發資料的 id(測試與開發共用同一個 Redis)。 */
    private const SUB = 999002;

    private const KEY_ID = 999002;

    private const FEATURE = 'echo';

    private const PERIOD = '2026-09-01T00:00:00Z';

    private function useKey(): string
    {
        return 'use:'.self::SUB.':'.self::FEATURE.':'.self::PERIOD;
    }

    private function rlKey(): string
    {
        return 'rl:'.self::KEY_ID.':'.self::FEATURE;
    }

    /** 假裝 dbap 回報本期已落地的用量(計數器新建時會來問,B4)。 */
    private function fakeDbapTotal(int $units, int $status = 200): void
    {
        config(['services.internal.dbap_url' => 'http://dbap.test']);
        Http::fake(['*/internal/usage/period-total*' => Http::response(['units' => $units], $status)]);
    }

    private function ttl(string $key): int
    {
        return (int) Redis::connection('shared')->ttl($key);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->forgetKeys();
    }

    protected function tearDown(): void
    {
        $this->forgetKeys();

        parent::tearDown();
    }

    private function forgetKeys(): void
    {
        Redis::connection('shared')->del($this->useKey());
        Redis::connection('shared')->del($this->rlKey());
    }

    public function test_rate_limit_的_key_一定帶著過期時間(): void
    {
        $meter = app(UsageMeter::class);

        $this->assertSame(0, $meter->rateLimit(self::KEY_ID, self::FEATURE, 2));

        $ttl = $this->ttl($this->rlKey());
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(60, $ttl);
    }

    public function test_超過限制回傳_retry_after_秒數(): void
    {
        $meter = app(UsageMeter::class);

        $this->assertSame(0, $meter->rateLimit(self::KEY_ID, self::FEATURE, 1));
        $this->assertGreaterThan(0, $meter->rateLimit(self::KEY_ID, self::FEATURE, 1));
    }

    public function test_漏設過期時間的舊_key_下次呼叫會補上(): void
    {
        // 模擬「INCR 成功、EXPIRE 還沒跑到就被殺」留下的永久 key。
        Redis::connection('shared')->set($this->rlKey(), 5);
        $this->assertSame(-1, $this->ttl($this->rlKey()));

        app(UsageMeter::class)->rateLimit(self::KEY_ID, self::FEATURE, 100);

        $this->assertGreaterThan(0, $this->ttl($this->rlKey()));
    }

    public function test_預留用量會設過期時間(): void
    {
        $this->fakeDbapTotal(0);
        $total = app(UsageMeter::class)->reserve(
            self::SUB, self::FEATURE, self::PERIOD, now()->addMonth()->toIso8601ZuluString(), 10,
        );

        $this->assertSame(10, $total);
        $this->assertGreaterThan(0, $this->ttl($this->useKey()));
    }

    public function test_回退一把已不存在的_key_不會留下永久_key(): void
    {
        // 預留的 key 已過期(或從未建立)才來回退:DECRBY 會造出一把沒有 TTL 的負值 key。
        // 它沒有任何資訊,留著就是 Redis 裡一把永久 key。
        app(UsageMeter::class)->release(self::SUB, self::FEATURE, self::PERIOD, 5);

        $this->assertFalse((bool) Redis::connection('shared')->exists($this->useKey()));
    }

    public function test_回退到負值時夾回零且保留過期時間(): void
    {
        $this->fakeDbapTotal(0);
        $meter = app(UsageMeter::class);
        $meter->reserve(self::SUB, self::FEATURE, self::PERIOD, now()->addMonth()->toIso8601ZuluString(), 10);

        // 回退比預留更多(併發下可能發生)→ 計數夾回 0,但 TTL 不可以跟著被清掉,
        // 否則這把 key 就永遠留在 Redis 裡。
        $meter->release(self::SUB, self::FEATURE, self::PERIOD, 30);

        $this->assertSame('0', (string) Redis::connection('shared')->get($this->useKey()));
        $this->assertGreaterThan(0, $this->ttl($this->useKey()));
    }

    public function test_計數器遺失後以_dbap_已落地用量為底重建(): void
    {
        // Redis 重啟 → use:* 不見了。若從 0 開始算,客戶等於拿回整期配額。
        $this->fakeDbapTotal(40);
        $meter = app(UsageMeter::class);
        $periodEnd = now()->addMonth()->toIso8601ZuluString();

        $this->assertSame(50, $meter->reserve(self::SUB, self::FEATURE, self::PERIOD, $periodEnd, 10));
        $this->assertSame('50', (string) Redis::connection('shared')->get($this->useKey()));

        // 計數器已存在 → 不再問 dbap。
        $this->assertSame(60, $meter->reserve(self::SUB, self::FEATURE, self::PERIOD, $periodEnd, 10));
        Http::assertSentCount(1);
    }

    public function test_查不到_dbap_時不補底數也不擋請求(): void
    {
        // 寧可少擋,不要擋錯:dbap 暫時不可用不該讓呼叫失敗。
        $this->fakeDbapTotal(0, 500);

        $total = app(UsageMeter::class)->reserve(
            self::SUB, self::FEATURE, self::PERIOD, now()->addMonth()->toIso8601ZuluString(), 10,
        );

        $this->assertSame(10, $total);
    }
}
