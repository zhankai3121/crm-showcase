<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RunAsyncFeature;
use App\Modules\ModuleRegistry;
use App\Services\InputValidator;
use App\Services\JobStore;
use App\Services\UsageMeter;
use App\Services\UsageReporter;
use App\Support\V1Error;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * 公開功能呼叫(CONTRACTS §2.1 流程 + §4 回應約定)。
 * 資格快照已由 AuthenticateApiKey 中介層放上 request。
 */
class FeatureController extends Controller
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly UsageMeter $meter,
        private readonly UsageReporter $reporter,
        private readonly JobStore $jobs,
        private readonly InputValidator $inputs,
    ) {}

    /** POST /v1/{feature} */
    public function invoke(Request $request, string $feature): JsonResponse
    {
        /** @var array<string,mixed> $snap */
        $snap = $request->attributes->get('snapshot');

        $module = $this->registry->find($feature);
        if ($module === null) {
            return response()->json(['error' => 'feature_unknown'], 404);
        }

        // 功能要在方案內(快照 features 有這列才算 allowed)。
        $rule = $snap['features'][$feature] ?? null;
        if (! is_array($rule) || ($rule['allowed'] ?? false) !== true) {
            return response()->json(['error' => 'feature_not_in_plan'], 403);
        }

        // 輸入先照模組宣告的 schema 驗過(D3),才輪到計量、限流、預留配額:
        // 格式錯的請求不該佔用配額,也不該讓 measure() 算出莫名其妙的單位數。
        $manifest = $module->manifest();
        $schema = is_array($manifest['input_schema'] ?? null) ? $manifest['input_schema'] : null;
        $errors = $this->inputs->validate($schema, (string) $request->getContent());
        if ($errors !== []) {
            return V1Error::make($request, 'invalid_input', 422, ['details' => $errors]);
        }

        $input = (array) $request->json()->all();
        $units = $module->measure($input);

        // rate limit。
        $retry = $this->meter->rateLimit((int) $snap['api_key_id'], $feature, $rule['rate_limit_per_min'] ?? null);
        if ($retry > 0) {
            return response()->json(['error' => 'rate_limited'], 429, ['Retry-After' => (string) $retry]);
        }

        // 配額(M4):原子預留後再判定,避免 read-then-write 競態超賣硬上限。
        // 先 INCRBY 佔用,硬上限(不允許超量)超過即回退並擋下;預留成功後計數即代表本次用量。
        $sub = (int) $snap['subscription_id'];
        $periodStart = (string) ($snap['period']['start'] ?? '');
        $periodEnd = (string) ($snap['period']['end'] ?? '');
        $included = $rule['included_quota'] ?? null;
        $overageAllowed = ($rule['overage_allowed'] ?? false) === true;
        $overageCap = $rule['overage_cap'] ?? null;

        // 硬上限(單位):不允許超量 → included;允許超量且有上限 → included + overage_cap;
        // included 為 null(無限內含)或允許超量且無上限 → 不設限(#5)。
        $hardLimit = null;
        if ($included !== null) {
            if (! $overageAllowed) {
                $hardLimit = (int) $included;
            } elseif ($overageCap !== null) {
                $hardLimit = (int) $included + (int) $overageCap;
            }
        }

        $total = $this->meter->reserve($sub, $feature, $periodStart, $periodEnd, $units);
        if ($hardLimit !== null && $total > $hardLimit) {
            $this->meter->release($sub, $feature, $periodStart, $units);   // 回退,不計入

            return response()->json(['error' => 'quota_exceeded'], 402);
        }

        // 來源 IP(供 dbap 多來源異常偵測 multi_ip;TrustProxies 已設 → 反代後方仍取真實客戶端)。
        $ip = $request->ip();

        // 慢功能 → 入 queue,回 202 + job_id。預留已佔用;job 失敗時回退(見 RunAsyncFeature)。
        if (! $module->isSync()) {
            $jobId = (string) Str::uuid();
            $this->jobs->put($jobId, ['status' => 'pending', 'api_key_id' => (int) $snap['api_key_id']]);
            RunAsyncFeature::dispatch($jobId, $feature, $input, (int) $snap['api_key_id'], $sub, $periodStart, $periodEnd, $units, $ip);

            return response()->json(['job_id' => $jobId], 202);
        }

        // 快功能 → 同步回結果。已於上方預留;失敗則回退預留 + 記 failed(不計費,鐵則5)。
        try {
            $result = $module->handle($input);
        } catch (\Throwable $e) {
            $this->meter->release($sub, $feature, $periodStart, $units);
            $this->reporter->record((int) $snap['api_key_id'], $sub, $feature, $units, 'failed', null, $ip);

            throw $e;
        }

        $this->reporter->record((int) $snap['api_key_id'], $sub, $feature, $units, 'success', null, $ip);

        return response()->json($result, 200);
    }
}
