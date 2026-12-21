<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\Subscription;
use App\Services\ApiKeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * API key 管理(REQUIREMENTS §5 存取與安全)。
 * 鐵則3:只存 sha256 雜湊,明文僅發行 / 輪換時回一次。規則集中在 ApiKeyService。
 */
class ApiKeyController extends Controller
{
    public function __construct(private readonly ApiKeyService $keys) {}

    /** GET /admin/api-keys?subscription_id=&member_id=&status= */
    public function index(Request $request): JsonResponse
    {
        $keys = ApiKey::query()
            ->with(['member:id,name,email', 'subscription:id,plan_id,status'])
            ->when($request->integer('subscription_id'), fn ($q, $id) => $q->where('subscription_id', $id))
            ->when($request->integer('member_id'), fn ($q, $id) => $q->where('member_id', $id))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->latest()
            ->get();

        return response()->json($keys);   // key_hash 由 model $hidden 隱藏
    }

    /** POST /admin/subscriptions/{subscription}/api-keys — 發行,明文只回這一次。expires_at 選填。 */
    public function store(Request $request, Subscription $subscription): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $result = $this->keys->issue(
            $subscription,
            $data['name'],
            isset($data['expires_at']) ? Carbon::parse($data['expires_at']) : null,
        );

        return response()->json([
            'api_key' => $result['key']->makeHidden('key_hash'),
            'plaintext' => $result['plaintext'],     // ⚠️ 只此一次
            'warning' => '明文金鑰只顯示一次,請立即保存。',
        ], 201);
    }

    /**
     * POST /admin/api-keys/{apiKey}/rotate — 輪換(D6)。
     * body:grace_hours(0–168,預設 24;0 = 舊鑰立刻失效,外洩時用)、expires_at(新鑰到期日,選填)。
     */
    public function rotate(Request $request, ApiKey $apiKey): JsonResponse
    {
        $data = $request->validate([
            'grace_hours' => ['nullable', 'integer', 'min:0', 'max:168'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        if ($apiKey->status !== 'active' || $apiKey->isExpired()) {
            throw new ApiException('API_KEY_NOT_ROTATABLE', '只能輪換使用中、尚未到期的金鑰。', 422);
        }

        $result = $this->keys->rotate(
            $apiKey,
            (int) ($data['grace_hours'] ?? 24),
            isset($data['expires_at']) ? Carbon::parse($data['expires_at']) : null,
        );

        return response()->json([
            'api_key' => $result['key']->makeHidden('key_hash'),
            'old_api_key' => $result['old']->makeHidden('key_hash'),
            'plaintext' => $result['plaintext'],     // ⚠️ 只此一次
            'warning' => '明文金鑰只顯示一次,請立即保存。舊金鑰會在寬限期結束時失效。',
        ], 201);
    }

    /** DELETE /admin/api-keys/{apiKey} — 撤銷(狀態 revoked + 清快照)。 */
    public function destroy(ApiKey $apiKey): JsonResponse
    {
        $this->keys->revoke($apiKey);

        return response()->json(['ok' => true]);
    }
}
