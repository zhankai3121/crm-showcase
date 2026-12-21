<?php

namespace Tests\Feature\Security;

use App\Models\Member;
use Illuminate\Http\Testing\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * API 契約與濫用防護(04-後端 C4.1~C4.3、07-資安 SEC-14/22)。
 */
class ApiContractTest extends TestCase
{
    public function test_錯誤回應有統一信封與_request_id(): void
    {
        $response = $this->getJson('/admin/me')->assertUnauthorized();

        $response->assertJsonStructure(['error' => ['code', 'message', 'request_id', 'details']]);
        $this->assertSame('UNAUTHENTICATED', $response->json('error.code'));
        $this->assertNotSame('', $response->json('error.request_id'));
        $this->assertSame($response->json('error.request_id'), $response->headers->get('X-Request-Id'));
    }

    public function test_驗證錯誤帶欄位細節(): void
    {
        $this->postJson('/admin/login', ['email' => ''])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['email']]]);
    }

    public function test_找不到資源回_404_信封(): void
    {
        $this->actingAsAgent();

        $this->getJson('/admin/members/999999')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_分頁筆數有上限(): void
    {
        $this->actingAsAgent();
        Member::factory()->count(3)->create();

        $response = $this->getJson('/admin/members?per_page=999999')->assertOk();

        // 上限 100:沒有上限的端點 = 沒有上限的爆炸半徑(BE-41)
        $this->assertLessThanOrEqual(100, (int) $response->json('per_page'));
    }

    public function test_回應帶限流標頭(): void
    {
        $this->actingAsAgent();

        $response = $this->getJson('/admin/members')->assertOk();

        $this->assertNotNull($response->headers->get('RateLimit-Limit'));
        $this->assertNotNull($response->headers->get('X-RateLimit-Remaining'));
    }

    public function test_登入超過次數被限流(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/admin/login', ['email' => 'ghost@example.test', 'password' => 'nope']);
        }

        $this->postJson('/admin/login', ['email' => 'ghost@example.test', 'password' => 'nope'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'RATE_LIMITED')
            ->assertHeader('Retry-After');
    }

    public function test_會員自助只回白名單欄位(): void
    {
        $member = Member::factory()->create();
        $this->actingAs($member, 'member');

        $response = $this->getJson('/member/api-keys')->assertOk();

        // key_hash 絕不出現在任何回應裡(鐵則3);Resource 也只列白名單欄位(BE-44)
        $this->assertStringNotContainsString('key_hash', $response->getContent() ?: '');
    }

    public function test_上傳_svg_被擋(): void
    {
        Storage::fake('public');
        $this->actingAsAgent();

        $svg = File::create('logo.png', 1);
        file_put_contents($svg->getRealPath(), '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->post('/admin/system/appearance/image', [
            'scope' => 'admin',
            'kind' => 'logo',
            'image' => $svg,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'UPLOAD_TYPE_REJECTED');
    }

    public function test_上傳的圖片會被重新編碼_清掉夾帶內容(): void
    {
        Storage::fake('public');
        $this->actingAsAgent();

        // 合法 PNG + 尾端夾帶 PHP(polyglot):重新編碼後夾帶內容必須消失
        $png = File::create('logo.png', 1);
        file_put_contents($png->getRealPath(), $this->onePixelPng().'<?php system($_GET[0]); ?>');

        $this->post('/admin/system/appearance/image', [
            'scope' => 'admin',
            'kind' => 'logo',
            'image' => $png,
        ], ['Accept' => 'application/json'])->assertOk();

        $stored = collect(Storage::disk('public')->allFiles('branding/admin'));
        $this->assertCount(1, $stored);
        $this->assertStringNotContainsString('<?php', (string) Storage::disk('public')->get((string) $stored->first()));
    }

    private function onePixelPng(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );
    }
}
