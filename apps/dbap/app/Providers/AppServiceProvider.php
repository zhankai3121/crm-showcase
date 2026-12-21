<?php

namespace App\Providers;

use App\Jobs\SendDiscordReport;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Services\DiscordReporter;
use App\Support\AuditDiff;
use App\Support\Broker\BrokerProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\SocialiteManager;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 受信任反代(值見 config/proxies.php)。必須在此設定而非 bootstrap/app.php:
        // withMiddleware closure 在 .env / config 載入前就執行,env() 取不到值;boot() 在
        // config 載入後、請求中介層管線前跑,TrustProxies::at() 對本次請求即生效。
        if (! is_null($proxies = config('proxies.trusted'))) {
            TrustProxies::at($proxies);
            // 只信任算真實來源 IP / scheme 需要的 header。Laravel 預設還信任
            // X-Forwarded-Host / -Prefix:Vite xfwd 不會送這兩個,一旦信任,外部客戶端
            // 可自帶 X-Forwarded-Host 污染 URL 生成 / signed route(dbap 的真實 host 來自
            // 原始 Host header,由 Vite 原樣轉入,不需靠 XFH)。
            TrustProxies::withHeaders(
                Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
            );
        }

        // 會員「使用 Google 登入」的 Socialite driver(經 OAuth broker)。只在 config 填齊時才會
        // 被建構(BrokerAuthController 先以 BrokerLogin::availableFor() 擋 404)。
        $this->app->afterResolving(SocialiteFactory::class, function (SocialiteManager $socialite): void {
            $socialite->extend('broker', fn ($app) => new BrokerProvider(
                $app['request'],
                (string) config('broker.client_id'),
                (string) config('broker.client_secret'),
                (string) config('broker.redirect'),
                (string) config('broker.base_url'),
                (string) config('broker.internal_url'),
            ));
        });

        // owner = 超管:通過所有權限檢查(含 permission: 中介層 / can())。
        Gate::before(fn (Agent $agent) => $agent->hasRole('owner') ? true : null);

        // 稽核變更詳情:更新前(尚未 syncOriginal)擷取前後值,供 AuditLogger 取用。
        // AuditLog 自身不記(避免自我遞迴 / 噪音)。
        // queue job 失敗 → 推報錯頻道(D1)。Horizon 的 failed 列表沒人天天去看,
        // 通知信 / 報錯送不出去這類事會安靜地壞好幾天。報錯 job 自己失敗不回報,否則會自我迴圈。
        Queue::failing(function (JobFailed $event): void {
            $name = $event->job->resolveName();
            if ($name === SendDiscordReport::class) {
                return;
            }
            DiscordReporter::report('dbap', 'error', "queue job 失敗:{$name}", [
                'exception' => $event->exception::class,
                'message' => mb_substr($event->exception->getMessage(), 0, 500),
                'queue' => $event->job->getQueue(),
            ]);
        });

        Event::listen('eloquent.updating: *', function (string $event, array $payload): void {
            $model = $payload[0] ?? null;
            if ($model instanceof Model && ! $model instanceof AuditLog) {
                AuditDiff::capture($model);
            }
        });
    }
}
