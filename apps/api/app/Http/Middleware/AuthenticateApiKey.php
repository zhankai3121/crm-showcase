<?php

namespace App\Http\Middleware;

use App\Exceptions\UpstreamUnavailable;
use App\Services\EntitlementClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 訂閱戶 API key 驗證(CONTRACTS §2.1 / §4)。
 * 取 Bearer / X-Api-Key 明文 → 解析資格快照(Redis + dbap fallback)→ 放上 request。
 *   無效 / 撤銷 key          → 401
 *   已到期 key                → 401 api_key_expired
 *   訂閱非生效(canceled 等)→ 403
 *   來源 IP 不在白名單        → 403
 *   dbap 不可用              → 503(帶 Retry-After)
 */
class AuthenticateApiKey
{
    public function __construct(private readonly EntitlementClient $entitlements) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plain = $this->extractKey($request);
        if ($plain === null) {
            return response()->json(['error' => 'missing_api_key'], 401);
        }

        try {
            $snapshot = $this->entitlements->resolve($plain);
        } catch (UpstreamUnavailable) {
            // 依賴故障回 503,不可以回「金鑰無效」:客戶會以為金鑰被撤而去輪換金鑰(P1-4)。
            return response()->json(['error' => 'upstream_unavailable'], 503, ['Retry-After' => '5']);
        }

        if ($snapshot === null) {
            return response()->json(['error' => 'invalid_api_key'], 401);
        }

        // 到期(D6):輪換後舊鑰的寬限結束、或管理員發行時設的到期日。和「無效」分開回,
        // 客戶才知道是該換新金鑰,而不是懷疑金鑰打錯。
        $expiresAt = $snapshot['expires_at'] ?? null;
        if (is_string($expiresAt) && $expiresAt !== '' && strtotime($expiresAt) <= time()) {
            return response()->json(['error' => 'api_key_expired'], 401);
        }

        // past_due = 催繳寬限期內的欠費訂閱,依 CONTRACTS §6.4 仍可呼叫(dbap 也刻意保留快照);
        // 逾寬限會被 dunning 轉 suspended,快照屆時即被刪除。
        if (! in_array($snapshot['status'] ?? '', ['active', 'trialing', 'past_due'], true)) {
            return response()->json(['error' => 'subscription_inactive'], 403);
        }

        // IP 白名單(有設才檢查)。掛在中介層 = 所有 v1 路由(含 GET /v1/jobs/{id})一致生效。
        if (! $this->ipAllowed($request->ip(), $snapshot['ip_whitelist'] ?? [])) {
            return response()->json(['error' => 'ip_not_allowed'], 403);
        }

        $request->attributes->set('snapshot', $snapshot);

        return $next($request);
    }

    private function extractKey(Request $request): ?string
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && $bearer !== '') {
            return $bearer;
        }
        $header = (string) $request->header('X-Api-Key', '');

        return $header !== '' ? $header : null;
    }

    /** @param  list<string>  $cidrs  空陣列 = 不限。 */
    private function ipAllowed(?string $ip, array $cidrs): bool
    {
        if ($cidrs === [] || $ip === null) {
            return true;
        }
        foreach ($cidrs as $cidr) {
            if ($this->inCidr($ip, (string) $cidr)) {
                return true;
            }
        }

        return false;
    }

    /** IPv4 + IPv6 皆支援;以 inet_pton 轉二進位後逐位元組 / 位元遮罩比對。 */
    private function inCidr(string $ip, string $cidr): bool
    {
        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }

        // 無 /N → 單一位址精確比對(inet_pton 會正規化 IPv6 寫法)。
        if (! str_contains($cidr, '/')) {
            $cidrBin = @inet_pton($cidr);

            return $cidrBin !== false && $ipBin === $cidrBin;
        }

        [$subnet, $bitsRaw] = explode('/', $cidr, 2);
        $subnetBin = @inet_pton($subnet);
        // 位址族不符(v4 vs v6,長度 4 vs 16)或格式錯 → 不符。
        if ($subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $bits = (int) $bitsRaw;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remBits > 0) {
            $mask = (0xFF << (8 - $remBits)) & 0xFF;

            return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
        }

        return true;
    }
}
