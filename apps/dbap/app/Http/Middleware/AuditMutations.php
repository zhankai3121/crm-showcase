<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 自動稽核安全網:記錄所有成功的寫入請求(POST/PUT/PATCH/DELETE)。
 * 若該請求已由 AuditLogger 手動記過(帶 domain meta),就跳過避免重複。
 * 子管理員任何操作都因此一定留痕,不靠 controller 記得寫。
 */
class AuditMutations
{
    private const MUTATING = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** 不自動稽核的路徑(高頻 / 非操作)。 */
    private const SKIP = ['system/client-errors'];

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /** 回應送出後才寫,不拖慢請求。 */
    public function terminate(Request $request, Response $response): void
    {
        if (! in_array($request->method(), self::MUTATING, true)) {
            return;
        }
        if ($request->attributes->get('audit_logged')) {
            return;   // controller 已手動記過
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            return;   // 失敗的操作不記(驗證 422 / 權限 403 等)
        }

        $user = $request->user();
        if ($user === null) {
            return;
        }

        $path = $request->path();
        foreach (self::SKIP as $skip) {
            if (str_contains($path, $skip)) {
                return;
            }
        }

        // 機密不進稽核表:任何有 audit.view 的子管理員都看得到這裡的 meta。
        // discord_webhook_url 的 token 等於發文權限;code / totp_secret 是兩步驟驗證的憑證(P2-7)。
        $params = $request->except([
            'password', 'password_confirmation', 'current_password', 'logo', 'image',
            'discord_webhook_url', 'code', 'totp_secret',
        ]);

        AuditLog::create([
            'actor_id' => $user->id,
            'action' => strtolower($request->method()).' '.$path,
            'meta' => ['params' => $params ?: null, 'status' => $status],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
