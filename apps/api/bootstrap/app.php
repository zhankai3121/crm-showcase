<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\CompleteV1Errors;
use App\Http\Middleware\LimitRequestBody;
use App\Http\Middleware\VerifyInternalToken;
use App\Jobs\SendErrorReport;
use App\Support\V1Error;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // readiness 檢查:不掛任何中介層(理由見 HealthController)。
            Route::get('/health', HealthController::class);

            // 公開 API(訂閱戶,帶 API key)。順序有意義(見 RateLimitServiceProvider):
            //   1. v1-ip 寬鬆 IP 節流:在金鑰驗證「之前」擋垃圾 key 猛打 → 每次 miss 同步打爆 dbap(H2)
            //   2. 請求內容上限 1 MB(D3):先擋,不讓大 body 進到任何解析 / 驗證
            //   3. 錯誤形狀補完 → 金鑰驗證(放上快照)
            //   4. v1-key 每把金鑰節流:要在驗證之後才知道是哪把金鑰
            Route::middleware([
                'throttle:v1-ip',
                LimitRequestBody::class,
                CompleteV1Errors::class,
                AuthenticateApiKey::class,
                'throttle:v1-key',
            ])
                ->prefix('v1')
                ->group(base_path('routes/v1.php'));

            // 內部端點(dbap→api):prefix internal + X-Internal-Token。
            Route::middleware(VerifyInternalToken::class)
                ->prefix('internal')
                ->group(base_path('routes/internal.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // request_id 最早指派:log 與錯誤回應都帶得上它(04-後端 C4.3)。
        $middleware->prepend(AssignRequestId::class);

        $middleware->alias([
            'api_key' => AuthenticateApiKey::class,
            'internal' => VerifyInternalToken::class,
        ]);

        // 受信任反代(M3)。IP 白名單靠 $request->ip() 判定,若前面有 nginx/traefik,
        // 需信任其 IP 才能從 X-Forwarded-For 取到真實客戶端。
        // 預設「不信任任何 proxy」→ 用直連來源 IP,避免訂閱戶偽造 XFF 繞過白名單。
        // 部署在反代後方時,把 TRUSTED_PROXIES 設為該 proxy 的 IP/CIDR(逗號分隔),或 '*'(僅當入口只有可信 LB 時)。
        $proxies = trim((string) env('TRUSTED_PROXIES', ''));
        if ($proxies !== '') {
            $middleware->trustProxies(
                at: $proxies === '*'
                    ? '*'
                    : array_values(array_filter(array_map('trim', explode(',', $proxies)))),
            );
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // api 端的伺服器錯誤(5xx / 未預期例外)非同步回報給 dbap 的統一報錯入口。
        // 跳過驗證 / 認證 / 4xx,避免把預期內錯誤也送出。
        $exceptions->report(function (Throwable $e): void {
            if ($e instanceof ValidationException
                || $e instanceof AuthenticationException) {
                return;
            }
            if ($e instanceof HttpExceptionInterface
                && $e->getStatusCode() < 500) {
                return;
            }

            SendErrorReport::dispatch('error', $e->getMessage(), [
                'exception' => $e::class,
                'file' => $e->getFile().':'.$e->getLine(),
            ]);
        });

        // v1/* 與 internal/* 一律回 JSON。
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('v1/*') || $request->is('internal/*') || $request->is('api/*'),
        );

        // 未預期的例外不得吐技術細節給訂閱戶(BE-43):一律 server_error + request_id,
        // 真正的原因只進 log 與報錯 webhook。4xx(abort / 驗證)維持原本行為。
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('v1/*')) {
                return null;
            }
            // 自帶完整回應的例外交回框架:限流的 response callback 就是這種(裡面已經是 v1 形狀),
            // 攔下來會被當成未預期例外改寫成 500。
            if ($e instanceof HttpResponseException) {
                return null;
            }
            // 超過 PHP post_max_size 時框架在路由前就拋這個;回 v1 的錯誤形狀,不要吐框架預設訊息。
            if ($e instanceof PostTooLargeException) {
                return V1Error::make($request, 'payload_too_large', 413);
            }
            if ($e instanceof ValidationException || $e instanceof HttpExceptionInterface) {
                return null;
            }

            return V1Error::make($request, 'server_error', 500);
        });
    })->create();
