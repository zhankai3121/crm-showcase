<?php

namespace Tests\Feature;

use App\Http\Middleware\LimitRequestBody;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 對外公開 API 的契約(CONTRACTS §4、04-後端 C4.3)。
 *
 * 這是唯一對訂閱戶開放的介面:錯誤形狀改了就是破壞性變更,所以用測試把它釘住。
 */
class PublicApiContractTest extends TestCase
{
    private const KEY = 'sk_live_testkey';

    /** 測試用的假訂閱 id(刻意不會撞到開發資料):用來清掉本測試寫出的 Redis 計數與待回報紀錄。 */
    private const SUB = 999001;

    /** 第二把金鑰:驗證「每把金鑰各自一個限流桶」。 */
    private const OTHER_KEY = 'sk_live_testkey_other';

    protected function setUp(): void
    {
        parent::setUp();

        // 成功路徑第一次預留會向 dbap 查本期已落地用量(計數器重建,B4);測試不打真的 dbap。
        // 這條 stub 只認 period-total,先註冊先比對,不會蓋掉各測試自己對 fallback 的假回應。
        Http::fake(['*/internal/usage/period-total*' => Http::response(['units' => 0])]);
    }

    /** 用真的 Redis 寫快照,不 mock 資料層(08-測試 C1.2)。 */
    private function putSnapshot(array $snapshot, string $key = self::KEY): void
    {
        Redis::connection('shared')->set('ent:'.hash('sha256', $key), json_encode($snapshot));
    }

    private function activeSnapshot(array $features, string $status = 'active'): array
    {
        return [
            'status' => $status,
            'subscription_id' => self::SUB,
            'api_key_id' => 1,
            'member_id' => 1,
            'period' => [
                'start' => now()->subDay()->toIso8601ZuluString(),
                'end' => now()->addMonth()->toIso8601ZuluString(),
            ],
            'features' => $features,
        ];
    }

    /** 快照裡 echo 這支功能的規則:無限內含、不限速 → 只驗狀態這道關卡。 */
    private function echoRule(): array
    {
        return ['echo' => [
            'allowed' => true,
            'unit' => 'characters',
            'rate_limit_per_min' => null,
            'included_quota' => null,
            'overage_allowed' => false,
            'overage_cap' => null,
        ]];
    }

    protected function tearDown(): void
    {
        $shared = Redis::connection('shared');
        $shared->del('ent:'.hash('sha256', self::KEY));
        $shared->del('ent:'.hash('sha256', self::OTHER_KEY));
        foreach ((array) $shared->keys('use:'.self::SUB.':*') as $key) {
            $shared->del((string) $key);
        }

        // 成功路徑會把一筆用量推進 usage:pending;假訂閱的紀錄留著只會讓排程 flush 噪音,
        // 從尾端取回(不是本測試寫的就放回去)。
        $pending = Redis::connection();
        // phpredis 的 rpop 在佇列空時回 false(不是 null),用 is_string 判斷才不會把 false 推回去變成一筆空字串。
        while (is_string($raw = $pending->rpop('usage:pending'))) {
            $row = json_decode($raw, true);
            if (! is_array($row) || ($row['subscription_id'] ?? null) !== self::SUB) {
                $pending->rpush('usage:pending', $raw);
                break;
            }
        }

        parent::tearDown();
    }

    public function test_沒帶金鑰回_401_並附代碼與追蹤碼(): void
    {
        $response = $this->postJson('/v1/echo', ['text' => 'hi'])->assertStatus(401);

        $response->assertJson(['error' => 'missing_api_key'])
            ->assertJsonStructure(['error', 'message', 'request_id']);
        $this->assertNotSame('', $response->json('request_id'));
        $this->assertSame($response->json('request_id'), $response->headers->get('X-Request-Id'));
    }

    public function test_無效金鑰回_401(): void
    {
        // Redis 沒有快照 → fallback 打 dbap;把 dbap 假裝成「查無此 key」
        Http::fake(['*' => Http::response([], 404)]);

        $this->postJson('/v1/echo', ['text' => 'hi'], ['Authorization' => 'Bearer sk_live_bogus_'.uniqid()])
            ->assertStatus(401)
            ->assertJson(['error' => 'invalid_api_key']);
    }

    public function test_訂閱非生效回_403(): void
    {
        $this->putSnapshot(['status' => 'canceled', 'subscription_id' => 1, 'features' => []]);

        $this->postJson('/v1/echo', ['text' => 'hi'], ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(403)
            ->assertJson(['error' => 'subscription_inactive']);
    }

    public function test_方案不含該功能回_403(): void
    {
        $this->putSnapshot($this->activeSnapshot([]));   // 空的 → 方案不含任何功能

        $this->postJson('/v1/echo', ['text' => 'hi'], ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(403)
            ->assertJson(['error' => 'feature_not_in_plan']);
    }

    public function test_未知功能回_404(): void
    {
        $this->putSnapshot($this->activeSnapshot(['no_such_feature' => ['included_quota' => null]]));

        $this->postJson('/v1/no_such_feature', [], ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(404)
            ->assertJson(['error' => 'feature_unknown']);
    }

    public function test_past_due_在寬限期內仍可呼叫(): void
    {
        // CONTRACTS §6.4:催繳寬限期內的訂閱轉 past_due 但「api 仍可用」,
        // dbap 也因此刻意保留快照。api 把它擋掉的話,BILLING_DUNNING_GRACE_DAYS 整個失效。
        $this->putSnapshot($this->activeSnapshot($this->echoRule(), status: 'past_due'));

        $this->postJson('/v1/echo', ['text' => 'hi'], ['Authorization' => 'Bearer '.self::KEY])
            ->assertOk();
    }

    public function test_來源位址不在白名單回_403(): void
    {
        $this->putSnapshot([...$this->activeSnapshot($this->echoRule()), 'ip_whitelist' => ['10.0.0.0/8']]);

        $this->postJson('/v1/echo', ['text' => 'hi'], ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(403)
            ->assertJson(['error' => 'ip_not_allowed']);
    }

    public function test_白名單對查工作結果端點也生效(): void
    {
        // 白名單檢查在中介層,所以 GET /v1/jobs/{id} 一樣擋(P2-5:以前只有 POST 檢查)。
        $this->putSnapshot([...$this->activeSnapshot($this->echoRule()), 'ip_whitelist' => ['10.0.0.0/8']]);

        $this->getJson('/v1/jobs/whatever', ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(403)
            ->assertJson(['error' => 'ip_not_allowed']);
    }

    public function test_dbap_不可用時回_503_而非金鑰無效(): void
    {
        // 快照剛過期又碰上 dbap 重啟:回 401 的話客戶會以為金鑰被撤而去輪換金鑰(P1-4)。
        config(['services.internal.dbap_url' => 'http://dbap.test']);
        Http::fake(['*' => Http::response([], 500)]);

        $response = $this->postJson('/v1/echo', ['text' => 'hi'], ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(503);

        $response->assertJson(['error' => 'upstream_unavailable'])
            ->assertJsonStructure(['error', 'message', 'request_id']);
        $this->assertSame('5', $response->headers->get('Retry-After'));
    }

    public function test_輸入不符合功能的_schema_回_422_並列出錯誤(): void
    {
        // echo 的 input_schema 要求 text 必填:缺了就不該被計量,也不該佔用配額(D3)。
        $this->putSnapshot($this->activeSnapshot($this->echoRule()));

        $response = $this->postJson('/v1/echo', ['txt' => 'typo'], ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(422)
            ->assertJson(['error' => 'invalid_input'])
            ->assertJsonStructure(['error', 'message', 'request_id', 'details' => [['path', 'message']]]);

        $this->assertNotEmpty($response->json('details'));
    }

    public function test_型別錯誤也擋在計量之前(): void
    {
        $this->putSnapshot($this->activeSnapshot($this->echoRule()));

        $this->postJson('/v1/echo', ['text' => ['not', 'a', 'string']], ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(422)
            ->assertJson(['error' => 'invalid_input']);
    }

    public function test_請求內容超過_1_mb_回_413(): void
    {
        // 擋在金鑰驗證之前:大 body 不該進到任何解析。
        $body = '{"text":"'.str_repeat('a', LimitRequestBody::MAX_BYTES).'"}';

        $this->call('POST', '/v1/echo', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
            ->assertStatus(413)
            ->assertJson(['error' => 'payload_too_large'])
            ->assertJsonStructure(['error', 'message', 'request_id']);
    }

    public function test_每把金鑰各自限流(): void
    {
        config(['services.v1.key_rate_per_min' => 2]);
        $this->putSnapshot($this->activeSnapshot($this->echoRule()));
        $this->putSnapshot([...$this->activeSnapshot($this->echoRule()), 'api_key_id' => 2], self::OTHER_KEY);

        // 查不存在的工作:便宜、不動配額,只驗限流這道關卡。
        $this->getJson('/v1/jobs/nope', ['Authorization' => 'Bearer '.self::KEY])->assertStatus(404);
        $this->getJson('/v1/jobs/nope', ['Authorization' => 'Bearer '.self::KEY])->assertStatus(404);

        $limited = $this->getJson('/v1/jobs/nope', ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(429)
            ->assertJson(['error' => 'rate_limited'])
            ->assertJsonStructure(['error', 'message', 'request_id']);
        $this->assertNotNull($limited->headers->get('Retry-After'));

        // 同一個 IP 的另一把金鑰不受影響:限流桶以金鑰為單位(驗證之後才分桶)。
        $this->getJson('/v1/jobs/nope', ['Authorization' => 'Bearer '.self::OTHER_KEY])->assertStatus(404);
    }

    public function test_每個_ip_的粗粒度限流擋在金鑰驗證之前(): void
    {
        config(['services.v1.ip_rate_per_min' => 2]);

        $this->postJson('/v1/echo', ['text' => 'hi'])->assertStatus(401);
        $this->postJson('/v1/echo', ['text' => 'hi'])->assertStatus(401);

        $this->postJson('/v1/echo', ['text' => 'hi'])
            ->assertStatus(429)
            ->assertJson(['error' => 'rate_limited']);
    }

    public function test_已到期的金鑰回_401_api_key_expired(): void
    {
        // 輪換後舊鑰寬限結束:和「金鑰無效」分開回,客戶才知道要換新金鑰(D6)。
        $this->putSnapshot([...$this->activeSnapshot($this->echoRule()), 'expires_at' => now()->subMinute()->toIso8601ZuluString()]);

        $this->getJson('/v1/jobs/nope', ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(401)
            ->assertJson(['error' => 'api_key_expired']);
    }

    public function test_尚未到期的金鑰照常可用(): void
    {
        $this->putSnapshot([...$this->activeSnapshot($this->echoRule()), 'expires_at' => now()->addHour()->toIso8601ZuluString()]);

        $this->getJson('/v1/jobs/nope', ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(404)
            ->assertJson(['error' => 'job_not_found']);
    }

    public function test_健康檢查不需要金鑰(): void
    {
        $this->get('/up')->assertOk();
    }
}
