<?php

namespace Tests\Unit;

use App\Exceptions\UpstreamUnavailable;
use App\Services\EntitlementClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 快照過期風暴的 singleflight(B3)。用真的 Redis 驗鎖;等待用可覆寫的 pause(),測試不真的睡。
 *
 * 要防的事:一把熱門金鑰的快照到期那一刻,同時進來的請求全部 miss、全部去打 dbap。
 */
class EntitlementClientTest extends TestCase
{
    private const KEY = 'sk_live_singleflight_test';

    private function hash(): string
    {
        return hash('sha256', self::KEY);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.dbap_url' => 'http://dbap.test']);
        $this->forget();
    }

    protected function tearDown(): void
    {
        $this->forget();
        parent::tearDown();
    }

    private function forget(): void
    {
        Redis::connection('shared')->del('ent:'.$this->hash());
        Redis::connection('shared')->del('ent:lock:'.$this->hash());
    }

    /** 不真的睡;第 $fillAt 次等待時「別人」把快照寫回來(0 = 永遠不寫)。 */
    private function client(int $fillAt = 0): EntitlementClient
    {
        return new class($this->hash(), $fillAt) extends EntitlementClient
        {
            public int $pauses = 0;

            public function __construct(private readonly string $hash, private readonly int $fillAt) {}

            protected function pause(): void
            {
                if (++$this->pauses === $this->fillAt) {
                    Redis::connection('shared')->set('ent:'.$this->hash, (string) json_encode(['status' => 'active', 'api_key_id' => 7]));
                }
            }
        };
    }

    public function test_別人正在查時等它寫回快照_不自己打_dbap(): void
    {
        Http::fake();
        Redis::connection('shared')->set('ent:lock:'.$this->hash(), '1');
        $client = $this->client(fillAt: 3);

        $snapshot = $client->resolve(self::KEY);

        $this->assertSame(7, $snapshot['api_key_id'] ?? null);
        Http::assertNothingSent();
    }

    public function test_等不到快照就自己查(): void
    {
        Http::fake(['*' => Http::response(['status' => 'active', 'api_key_id' => 8])]);
        Redis::connection('shared')->set('ent:lock:'.$this->hash(), '1');

        $snapshot = $this->client()->resolve(self::KEY);

        $this->assertSame(8, $snapshot['api_key_id'] ?? null);
        Http::assertSentCount(1);
    }

    public function test_搶到鎖的查完會釋放鎖(): void
    {
        Http::fake(['*' => Http::response(['status' => 'active', 'api_key_id' => 9])]);

        $this->client()->resolve(self::KEY);

        Http::assertSentCount(1);
        $this->assertSame(0, (int) Redis::connection('shared')->exists('ent:lock:'.$this->hash()));
    }

    public function test_dbap_失敗時鎖也會釋放(): void
    {
        // 不釋放的話,接下來 3 秒內這把金鑰的每個請求都要白等 1 秒。
        Http::fake(['*' => Http::response([], 500)]);

        try {
            $this->client()->resolve(self::KEY);
            $this->fail('dbap 回 500 應拋 UpstreamUnavailable');
        } catch (UpstreamUnavailable) {
            // 預期
        }

        $this->assertSame(0, (int) Redis::connection('shared')->exists('ent:lock:'.$this->hash()));
    }
}
