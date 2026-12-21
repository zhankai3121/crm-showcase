<?php

use App\Exceptions\ApiException;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuditMutations;
use App\Http\Middleware\EnforceCredentialChange;
use App\Http\Middleware\EnforceTwoFactorEnrollment;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\NormalizeApiErrors;
use App\Http\Middleware\RateLimitHeaders;
use App\Http\Middleware\VerifyInternalToken;
use App\Services\DiscordReporter;
use App\Support\ApiErrorEnvelope;
use App\Support\SignedInHint;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // readiness 檢查:不掛任何中介層(web 群組的 session 會在 DB 掛掉時先炸,
            // 讓健康檢查回 500 而不是能指出壞掉相依的 503)。
            Route::get('/health', HealthController::class);

            // 外部金流 Webhook(ROADMAP §3.3):不掛 session / CSRF,靠閘道簽章驗證 + 冪等 + 限流保護。
            Route::middleware([
                NormalizeApiErrors::class,
                'throttle:payment-webhook',
            ])
                ->prefix('webhooks')
                ->group(base_path('routes/webhooks.php'));

            // 內部契約端點(CONTRACTS §2):prefix internal + X-Internal-Token,不掛 web 中介層(無 CSRF/session)。
            Route::middleware([VerifyInternalToken::class, NormalizeApiErrors::class])
                ->prefix('internal')
                ->group(base_path('routes/internal.php'));

            // 管理後台 API(front 消費)。認證走 session cookie(guard web)——憑證放
            // HttpOnly cookie,XSS 讀不到;localStorage 裡的 token 讀得到。代價是要防 CSRF,
            // 所以這組掛的是 web 群組的四件套(cookie 加解密 → session → CSRF 驗證)。
            // 前端打同網域相對路徑(由各自的 nginx / vite proxy 轉進來),cookie 因此是同源的。
            // SubstituteBindings 必要:這組不在 web/api 群組內,沒它 route-model binding 不會跑。
            Route::middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ValidateCsrfToken::class,
                SubstituteBindings::class,
                AuditMutations::class,
                NormalizeApiErrors::class,
                'throttle:admin-api',
            ])
                ->prefix('admin')
                ->group(base_path('routes/admin.php'));

            // 會員自助前端(front-member)API。同樣是 session cookie,但 guard 是 member
            // (provider = members 表)。正式環境兩個前端是不同網域 → cookie 天然隔離。
            Route::middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ValidateCsrfToken::class,
                SubstituteBindings::class,
                NormalizeApiErrors::class,
                'throttle:member-api',
            ])
                ->prefix('member')
                ->group(base_path('routes/member.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // request_id 要最早指派:之後每一行 log、每一個錯誤回應都帶得上它(C4.3)。
        $middleware->prepend(AssignRequestId::class);

        // RateLimitHeaders 必須是最外層:Laravel 會依 middlewarePriority 把 ThrottleRequests
        // 排到很前面,它的 X-RateLimit-* 是在回程「最後」才寫上去的;掛在群組裡會比它先跑完,
        // 什麼都看不到。
        $middleware->prepend(RateLimitHeaders::class);

        // 「登入提示」cookie 不加密:前端要讀得到它才能決定要不要打 /me。
        // 它只有 '1',沒有任何憑證意義——真正的憑證是 HttpOnly 的 session cookie。
        $middleware->encryptCookies(except: SignedInHint::NAMES);

        $middleware->alias([
            'internal' => VerifyInternalToken::class,
            'must_change' => EnforceCredentialChange::class,
            'active' => EnsureAccountActive::class,
            'require_2fa' => EnforceTwoFactorEnrollment::class,
            // spatie RBAC(角色:owner / support / billing)。
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);

        // admin/* 與 member/* 是純 API,沒有 login 路由。Authenticate 中介層預設會呼叫
        // route('login') 去導向——該路由不存在 → RouteNotFoundException → 500,
        // 未認證的請求因此回 500 而不是 401(帶 Accept: application/json 時剛好躲過,
        // 所以瀏覽器 XHR 看起來正常,curl / 健康檢查 / 煙霧測試卻拿到 500)。
        // 回傳 null = 不導向 → 照常拋 AuthenticationException → 走下面的 401 JSON。
        $middleware->redirectGuestsTo(fn () => null);

        // 受信任反代(TRUSTED_PROXIES)刻意「不」在這裡設定:此 closure 在 .env / config
        // 載入前就執行,env() 會是空值 → trustProxies 形同虛設。改在 config/proxies.php
        // 讀值、App\Providers\AppServiceProvider::boot() 以 TrustProxies::at() 套用。
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // dbap 端的伺服器錯誤(5xx / 未預期例外)推到 Discord 報錯 webhook。
        // 不回傳 false → Laravel 仍照常寫進 laravel.log(系統頁日誌檢視要讀)。
        // 跳過驗證 / 認證 / 4xx,避免把預期內錯誤也丟到頻道。
        $exceptions->report(function (Throwable $e): void {
            if ($e instanceof ValidationException
                || $e instanceof AuthenticationException) {
                return;
            }
            if ($e instanceof HttpExceptionInterface
                && $e->getStatusCode() < 500) {
                return;
            }

            DiscordReporter::report('dbap', 'error', $e->getMessage(), [
                'exception' => $e::class,
                'file' => $e->getFile().':'.$e->getLine(),
            ]);
        });

        // api/*、internal/*、admin/*、member/*、webhooks/* 一律回 JSON(這些都是 API 端點,錯誤不該吐 HTML / 轉址到 login)。
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || $request->is('internal/*')
                || $request->is('admin/*')
                || $request->is('member/*')
                || $request->is('webhooks/*'),
        );

        // 統一錯誤契約(C4.3 / BE-43):所有 API 端點的例外都回同一個信封,
        // 帶穩定 code 與 request_id;5xx 的訊息在正式環境換成通用句子,不吐技術細節。
        // (未認證也走這裡:即使 client 沒帶 Accept: application/json,也別轉址到不存在的 login。)
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! ($request->is('api/*')
                || $request->is('internal/*')
                || $request->is('admin/*')
                || $request->is('member/*')
                || $request->is('webhooks/*'))) {
                return null;
            }

            return match (true) {
                // 自帶完整回應的例外(限流的 responseCallback 就是這種)交回 Laravel:
                // 它裡面裝的已經是我們的信封,再包一次只會變成 500。
                $e instanceof HttpResponseException => null,
                $e instanceof ApiException => ApiErrorEnvelope::make(
                    $request, $e->status, $e->getMessage(), $e->errorCode, $e->details,
                ),
                $e instanceof ValidationException => ApiErrorEnvelope::make(
                    $request, 422, $e->getMessage(), 'VALIDATION_FAILED', $e->errors(),
                ),
                $e instanceof AuthenticationException => ApiErrorEnvelope::make(
                    $request, 401, '請重新登入。', 'UNAUTHENTICATED',
                ),
                $e instanceof AuthorizationException => ApiErrorEnvelope::make(
                    $request, 403, '沒有執行這個操作的權限。', 'FORBIDDEN',
                ),
                $e instanceof ModelNotFoundException => ApiErrorEnvelope::make(
                    $request, 404, '找不到指定的資料。', 'NOT_FOUND',
                ),
                // abort(4xx, '訊息') 這類是刻意給使用者看的;5xx 的訊息在信封裡會被換掉。
                $e instanceof HttpExceptionInterface => tap(ApiErrorEnvelope::make(
                    $request,
                    $e->getStatusCode(),
                    $e->getMessage() ?: ApiErrorEnvelope::codeFor($e->getStatusCode()),
                ), fn ($response) => $response->headers->add($e->getHeaders())),
                default => ApiErrorEnvelope::make($request, 500, $e->getMessage(), 'SERVER_ERROR'),
            };
        });
    })->create();
