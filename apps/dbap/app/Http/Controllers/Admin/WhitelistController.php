<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\Whitelist;
use App\Services\ActivityLogger;
use App\Services\AuditLogger;
use App\Services\EntitlementService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * API key 的 IP 白名單 CRUD(L5)。schema + 資格快照本就支援 ip_whitelist,但缺管理端點 →
 * 白名單實務上恆空(等於不限)。此控制器補上;任何變動即刷新該金鑰的 Redis 快照(api 端立即生效)。
 */
class WhitelistController extends Controller
{
    public function __construct(private readonly EntitlementService $entitlements) {}

    /** GET /admin/api-keys/{apiKey}/whitelist */
    public function index(ApiKey $apiKey): JsonResponse
    {
        return response()->json($apiKey->whitelistEntries()->orderBy('id')->get());
    }

    /** POST /admin/api-keys/{apiKey}/whitelist — 新增一條 IPv4/IPv6 位址或 CIDR。 */
    public function store(Request $request, ApiKey $apiKey): JsonResponse
    {
        $data = $request->validate([
            'ip_cidr' => ['required', 'string', 'max:64', $this->cidrRule()],
        ]);

        // 同一金鑰同一條目不重複。
        if ($apiKey->whitelistEntries()->where('ip_cidr', $data['ip_cidr'])->exists()) {
            throw ValidationException::withMessages(['ip_cidr' => ['此條目已存在。']]);
        }

        $entry = $apiKey->whitelistEntries()->create(['ip_cidr' => $data['ip_cidr']]);

        $this->entitlements->refreshByKeyHash($apiKey->key_hash);

        AuditLogger::record('api_key.whitelist_add', $apiKey, ['ip_cidr' => $data['ip_cidr']]);
        if ($apiKey->member) {
            ActivityLogger::record($apiKey->member, 'note', "新增 IP 白名單 {$data['ip_cidr']}(key {$apiKey->key_prefix}…)");
        }

        return response()->json($entry, 201);
    }

    /** DELETE /admin/api-keys/{apiKey}/whitelist/{whitelist} */
    public function destroy(ApiKey $apiKey, Whitelist $whitelist): JsonResponse
    {
        if ($whitelist->api_key_id !== $apiKey->id) {
            abort(404);
        }

        $ip = $whitelist->ip_cidr;
        $whitelist->delete();

        $this->entitlements->refreshByKeyHash($apiKey->key_hash);

        AuditLogger::record('api_key.whitelist_remove', $apiKey, ['ip_cidr' => $ip]);

        return response()->json(['ok' => true]);
    }

    /** 驗證 IPv4/IPv6 位址,或帶 /N 前綴的 CIDR(位元數須符合位址族)。 */
    private function cidrRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $value = (string) $value;
            $ip = $value;
            $bits = null;

            if (str_contains($value, '/')) {
                [$ip, $bitsRaw] = explode('/', $value, 2);
                if ($bitsRaw === '' || ! ctype_digit($bitsRaw)) {
                    $fail('前綴長度格式錯誤。');

                    return;
                }
                $bits = (int) $bitsRaw;
            }

            $isV4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            $isV6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
            if (! $isV4 && ! $isV6) {
                $fail('不是有效的 IP 位址。');

                return;
            }

            if ($bits !== null) {
                $max = $isV4 ? 32 : 128;
                if ($bits < 0 || $bits > $max) {
                    $fail("前綴長度須介於 0 與 {$max} 之間。");
                }
            }
        };
    }
}
