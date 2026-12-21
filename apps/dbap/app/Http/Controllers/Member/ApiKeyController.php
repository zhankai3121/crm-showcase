<?php

namespace App\Http\Controllers\Member;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Member\ApiKeyResource;
use App\Models\Member;
use App\Models\Subscription;
use App\Services\ApiKeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * 會員自助管理自己的 API 金鑰(D6)。
 *
 * 兩條規則,少一條就是 IDOR:
 *   - 範圍一律從 $request->user() 收斂:訂閱與金鑰都只查「自己的」,別人的一律 404(不洩漏存在與否)。
 *   - 只能對生效中的訂閱發行,每個訂閱有上限——被盜的會員帳號不能無限生金鑰。
 * 金流 / 訂閱 / 權益本身仍然只能由管理端改(鐵則1);金鑰是存取憑證,不是權益。
 */
class ApiKeyController extends Controller
{
    public function __construct(private readonly ApiKeyService $keys) {}

    /** POST /member/api-keys — body:subscription_id、name。明文只回這一次。 */
    public function store(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $data = $request->validate([
            'subscription_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:100'],
        ]);

        /** @var Subscription $subscription */
        $subscription = $member->subscriptions()->whereKey($data['subscription_id'])->firstOrFail();

        if (! in_array($subscription->status, Subscription::LIVE_STATUSES, true)) {
            throw new ApiException('SUBSCRIPTION_NOT_LIVE', '這個訂閱目前不是生效狀態,無法發行金鑰。', 422);
        }

        $max = (int) config('services.member.max_active_keys_per_subscription', 5);
        $active = $subscription->apiKeys()
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now()))
            ->count();
        if ($active >= $max) {
            throw new ApiException('API_KEY_LIMIT_REACHED', "每個訂閱最多 {$max} 把使用中的金鑰,請先撤銷不用的金鑰。", 422);
        }

        $result = $this->keys->issue($subscription, $data['name'], null, 'member');

        return response()->json([
            'api_key' => ApiKeyResource::make($result['key']),
            'plaintext' => $result['plaintext'],      // ⚠️ 只此一次
            'warning' => '明文金鑰只顯示一次,請立即保存。',
        ], 201);
    }

    /** DELETE /member/api-keys/{apiKey} — 撤銷自己的金鑰;別人的 / 不存在的一律 404。 */
    public function destroy(Request $request, string $apiKey): JsonResponse
    {
        $key = $this->member($request)->apiKeys()->whereKey((int) $apiKey)->firstOrFail();

        $this->keys->revoke($key, 'member');

        return response()->json(['ok' => true]);
    }

    private function member(Request $request): Member
    {
        $member = $request->user();
        assert($member instanceof Member);

        return $member;
    }
}
