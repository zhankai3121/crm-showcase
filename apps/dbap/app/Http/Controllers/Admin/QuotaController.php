<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Feature;
use App\Models\Plan;
use App\Services\AuditLogger;
use App\Services\EntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 方案 × 功能 配額設定(REQUIREMENTS §5 功能與配額;混合計費核心)。
 * 「此列存在」= 此方案允許此功能。變動後刷新該方案所有 active 金鑰的 Redis 快照(CONTRACTS §2.1)。
 */
class QuotaController extends Controller
{
    public function __construct(private readonly EntitlementService $entitlements) {}

    /** PUT /admin/plans/{plan}/quotas — upsert 一筆(feature_id + 配額欄位)。 */
    public function upsert(Request $request, Plan $plan): JsonResponse
    {
        $data = $request->validate([
            'feature_id' => ['required', 'integer', 'exists:features,id'],
            'included_quota' => ['nullable', 'integer', 'min:0'],
            'overage_unit_price' => ['nullable', 'numeric', 'min:0'],
            'overage_block_size' => ['sometimes', 'integer', 'min:1'],
            'overage_cap' => ['nullable', 'integer', 'min:0'],   // included 之上可超量的單位數;null = 無上限
            'rate_limit_per_min' => ['nullable', 'integer', 'min:1'],
        ]);

        $quota = $plan->planFeatureQuotas()->updateOrCreate(
            ['feature_id' => $data['feature_id']],
            [
                'included_quota' => $data['included_quota'] ?? null,
                'overage_unit_price' => $data['overage_unit_price'] ?? null,
                'overage_block_size' => $data['overage_block_size'] ?? 1,
                'overage_cap' => $data['overage_cap'] ?? null,
                'rate_limit_per_min' => $data['rate_limit_per_min'] ?? null,
            ],
        );

        $this->entitlements->refreshPlan($plan);
        AuditLogger::record('plan.quota_upsert', $plan, [
            'feature_id' => $data['feature_id'],
            'included_quota' => $quota->included_quota,
        ]);

        return response()->json($quota->load('feature'));
    }

    /** DELETE /admin/plans/{plan}/quotas/{feature} — 移除此方案對此功能的存取。 */
    public function destroy(Plan $plan, Feature $feature): JsonResponse
    {
        $plan->planFeatureQuotas()->where('feature_id', $feature->id)->delete();

        $this->entitlements->refreshPlan($plan);
        AuditLogger::record('plan.quota_remove', $plan, ['feature_id' => $feature->id]);

        return response()->json(['ok' => true]);
    }
}
