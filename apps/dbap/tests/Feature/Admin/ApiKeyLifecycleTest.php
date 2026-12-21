<?php

namespace Tests\Feature\Admin;

use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\Subscription;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 金鑰到期與輪換(D6)。斷言打在 Redis 快照上:api 看到什麼,客戶就得到什麼。
 */
class ApiKeyLifecycleTest extends TestCase
{
    /** @var list<string> */
    private array $hashes = [];

    protected function tearDown(): void
    {
        foreach ($this->hashes as $hash) {
            Redis::connection('shared')->del('ent:'.$hash);
        }
        parent::tearDown();
    }

    /** @return array<string, mixed>|null */
    private function snapshot(string $hash): ?array
    {
        $this->hashes[] = $hash;
        $raw = Redis::connection('shared')->get('ent:'.$hash);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /** @param  array<string, mixed>  $body */
    private function issue(array $body = []): ApiKey
    {
        $subscription = Subscription::factory()->create();
        $id = $this->postJson("/admin/subscriptions/{$subscription->id}/api-keys", ['name' => 'prod', ...$body])
            ->assertCreated()
            ->json('api_key.id');

        return ApiKey::query()->whereKey((int) $id)->firstOrFail();
    }

    public function test_發行時可設到期日且寫進快照(): void
    {
        $this->actingAsAgent();
        $key = $this->issue(['expires_at' => now()->addDays(90)->toIso8601String()]);

        $this->assertNotNull($key->expires_at);
        $this->assertNotNull($this->snapshot($key->key_hash)['expires_at'] ?? null);
    }

    public function test_到期日不能是過去(): void
    {
        $this->actingAsAgent();
        $subscription = Subscription::factory()->create();

        $this->postJson("/admin/subscriptions/{$subscription->id}/api-keys", ['name' => 'x', 'expires_at' => now()->subDay()->toIso8601String()])
            ->assertStatus(422);
    }

    public function test_輪換發新鑰_舊鑰在寬限後到期_白名單沿用(): void
    {
        $this->actingAsAgent();
        $old = $this->issue();
        $old->whitelistEntries()->create(['ip_cidr' => '10.0.0.0/8']);

        $response = $this->postJson("/admin/api-keys/{$old->id}/rotate", ['grace_hours' => 24])->assertCreated();

        $new = ApiKey::query()->whereKey((int) $response->json('api_key.id'))->firstOrFail();
        $this->assertStringStartsWith('sk_live_', (string) $response->json('plaintext'));
        $this->assertSame(hash('sha256', (string) $response->json('plaintext')), $new->key_hash);

        // 舊鑰:約 24 小時後到期,快照已刷新
        $old->refresh();
        $this->assertNotNull($old->expires_at);
        $this->assertTrue($old->expires_at->between(now()->addHours(23), now()->addHours(25)));
        $this->assertNotNull($this->snapshot($old->key_hash)['expires_at'] ?? null);

        // 新鑰:不過期、白名單跟著過來
        $newSnapshot = $this->snapshot($new->key_hash) ?? [];
        $this->assertArrayHasKey('expires_at', $newSnapshot);
        $this->assertNull($newSnapshot['expires_at']);
        $this->assertSame(['10.0.0.0/8'], $newSnapshot['ip_whitelist'] ?? null);

        $this->assertTrue(AuditLog::where('action', 'api_key.rotate')->where('target_id', $old->id)->exists());
    }

    public function test_寬限為零時舊鑰立刻失效(): void
    {
        $this->actingAsAgent();
        $old = $this->issue();

        $this->postJson("/admin/api-keys/{$old->id}/rotate", ['grace_hours' => 0])->assertCreated();

        $this->assertTrue($old->refresh()->isExpired());
    }

    public function test_已撤銷的金鑰不能輪換(): void
    {
        $this->actingAsAgent();
        $old = $this->issue();
        $this->deleteJson("/admin/api-keys/{$old->id}")->assertOk();

        $this->postJson("/admin/api-keys/{$old->id}/rotate")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'API_KEY_NOT_ROTATABLE');
    }

    public function test_沒有金鑰管理權限不能輪換(): void
    {
        $this->actingAsAgent();
        $key = $this->issue();

        $this->actingAsAgent('support', ['apikeys.view']);
        $this->postJson("/admin/api-keys/{$key->id}/rotate")->assertStatus(403);
    }
}
