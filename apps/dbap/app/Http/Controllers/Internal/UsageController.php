<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\Feature;
use App\Models\UsageRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * 用量回報(CONTRACTS §2.2)。api 批次回報、由 dbap 寫入 usage_records(計費 source of truth)。
 * 以 idempotency_key 冪等(unique index + insertOrIgnore)→ 重送不重複計。
 * failed 紀錄照存,計費聚合時自會排除(§6,鐵則5)。
 */
class UsageController extends Controller
{
    /** POST /internal/usage/batch */
    public function batch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'records' => ['required', 'array', 'min:1'],
            'records.*.idempotency_key' => ['required', 'string', 'max:255'],
            'records.*.api_key_id' => ['required', 'integer'],
            'records.*.subscription_id' => ['required', 'integer'],
            'records.*.feature' => ['required', 'string'],          // feature code(模組代碼)
            'records.*.units' => ['required', 'integer', 'min:0'],
            'records.*.status' => ['required', 'in:success,failed'],
            'records.*.external_ref' => ['nullable', 'string', 'max:255'],
            'records.*.ip' => ['nullable', 'ip'],
            'records.*.occurred_at' => ['required', 'date'],
        ]);

        $records = collect($data['records']);

        // feature code → id(api 以 code 回報,dbap 存 feature_id)。
        $featureIds = Feature::query()
            ->whereIn('code', $records->pluck('feature')->unique())
            ->pluck('id', 'code');

        // api_key_id → 其歸屬 subscription_id(縱深防禦 H3:api 送來的歸屬不可信,
        // 以 dbap 為權威交叉驗證。api_key 不存在、或與送入 subscription_id 不符 → 拒收該筆,不寫入計費)。
        $keyToSub = ApiKey::query()
            ->whereIn('id', $records->pluck('api_key_id')->unique())
            ->pluck('subscription_id', 'id');

        $now = now();
        $rows = [];
        $rejected = [];

        foreach ($records as $r) {
            $featureId = $featureIds[$r['feature']] ?? null;
            if ($featureId === null) {
                $rejected[] = $r['feature'];           // 未知 feature(api 尚未 sync manifest)→ 跳過

                continue;
            }

            // api_key 歸屬必須與送入 subscription_id 一致,否則視為偽造歸屬,拒收。
            if (($keyToSub[$r['api_key_id']] ?? null) !== (int) $r['subscription_id']) {
                $rejected[] = "key:{$r['api_key_id']}";

                continue;
            }

            $rows[] = [
                'idempotency_key' => $r['idempotency_key'],
                'api_key_id' => $r['api_key_id'],
                'subscription_id' => $r['subscription_id'],
                'feature_id' => $featureId,
                'units' => $r['units'],
                'status' => $r['status'],
                'external_ref' => $r['external_ref'] ?? null,
                'ip_address' => $r['ip'] ?? null,
                'occurred_at' => Carbon::parse($r['occurred_at']),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // insertOrIgnore:依 idempotency_key unique 去重(含批內重複與並發重送)。回傳實際插入筆數。
        $accepted = $rows === [] ? 0 : UsageRecord::insertOrIgnore($rows);
        $duplicated = count($rows) - $accepted;

        // L2:usage 回報即代表金鑰「被使用過」,順手更新 api_keys.last_used_at
        // (鐵則2:api 不寫業務 DB,由 dbap 落地)。每把金鑰取本批最新 occurred_at,
        // 只在比現值新時才寫。occurred_at 由 api 提供,夾到不超過 now 防偽造未來時間。
        $this->touchLastUsed($rows, $now);

        $response = ['accepted' => $accepted, 'duplicated' => $duplicated];
        if ($rejected !== []) {
            $response['rejected'] = array_values(array_unique($rejected));
        }

        return response()->json($response);
    }

    /**
     * GET /internal/usage/period-total?subscription_id=&feature=&period_start=
     *
     * 本期已落地的成功用量(CONTRACTS §2.2)。api 的 `use:*` 計數器是配額硬上限的依據,
     * Redis 重啟 / 被清掉後會從 0 開始 = 客戶拿回整期配額;api 在計數器新建時以這個數字為底(B4)。
     * 只算 success(失敗不計費,也不佔配額)、只算 occurred_at >= period_start。
     */
    public function periodTotal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subscription_id' => ['required', 'integer'],
            'feature' => ['required', 'string', 'max:100'],
            'period_start' => ['required', 'date'],
        ]);

        $featureId = Feature::query()->where('code', $data['feature'])->value('id');
        if ($featureId === null) {
            return response()->json(['units' => 0]);
        }

        $units = UsageRecord::query()
            ->where('subscription_id', (int) $data['subscription_id'])
            ->where('feature_id', $featureId)
            ->where('status', 'success')
            ->where('occurred_at', '>=', Carbon::parse($data['period_start']))
            ->sum('units');

        return response()->json(['units' => (int) $units]);
    }

    /**
     * 依本批 usage 更新每把金鑰的 last_used_at(取最新 occurred_at,夾到不超過 now)。
     * 只在新值較現值新(或現值為 null)時才寫,避免亂序回報把時間往回退。
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function touchLastUsed(array $rows, Carbon $now): void
    {
        $latest = [];   // api_key_id → 最新 Carbon
        foreach ($rows as $row) {
            $ts = $row['occurred_at']->gt($now) ? $now : $row['occurred_at'];
            $kid = $row['api_key_id'];
            if (! isset($latest[$kid]) || $ts->gt($latest[$kid])) {
                $latest[$kid] = $ts;
            }
        }

        foreach ($latest as $kid => $ts) {
            ApiKey::where('id', $kid)
                ->where(fn ($q) => $q->whereNull('last_used_at')->orWhere('last_used_at', '<', $ts))
                ->update(['last_used_at' => $ts]);
        }
    }
}
