<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 方案管理(REQUIREMENTS §5 訂閱與方案)。月費 / 幣別 / 狀態;配額另由 QuotaController 管。
 */
class PlanController extends Controller
{
    /** GET /admin/plans */
    public function index(): JsonResponse
    {
        return response()->json(
            Plan::withCount('subscriptions')
                ->with('planFeatureQuotas.feature:id,code,name,unit')
                ->orderBy('price_monthly')
                ->get()
        );
    }

    /** GET /admin/plans/{plan} */
    public function show(Plan $plan): JsonResponse
    {
        return response()->json(
            $plan->load('planFeatureQuotas.feature')->loadCount('subscriptions')
        );
    }

    /** POST /admin/plans — 建立方案(可同時指定服務說明、是否開放會員自助訂閱與初始功能配額)。 */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:plans,code'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'price_monthly' => ['required', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'status' => ['sometimes', 'in:active,archived'],
            'is_public' => ['sometimes', 'boolean'],
            'quotas' => ['sometimes', 'array'],
            'quotas.*.feature_id' => ['required', 'integer', 'exists:features,id'],
            'quotas.*.included_quota' => ['nullable', 'integer', 'min:0'],
            'quotas.*.overage_unit_price' => ['nullable', 'numeric', 'min:0'],
            'quotas.*.overage_block_size' => ['sometimes', 'integer', 'min:1'],
            'quotas.*.overage_cap' => ['nullable', 'integer', 'min:0'],
            'quotas.*.rate_limit_per_min' => ['nullable', 'integer', 'min:1'],
        ]);

        $quotas = $data['quotas'] ?? [];
        unset($data['quotas']);

        $plan = Plan::create([
            ...$data,
            'currency' => strtoupper((string) ($data['currency'] ?? 'TWD')),
            'status' => $data['status'] ?? 'active',
            'is_public' => $data['is_public'] ?? true,
        ]);

        foreach ($quotas as $q) {
            $plan->planFeatureQuotas()->updateOrCreate(
                ['feature_id' => $q['feature_id']],
                [
                    'included_quota' => $q['included_quota'] ?? null,
                    'overage_unit_price' => $q['overage_unit_price'] ?? null,
                    'overage_block_size' => $q['overage_block_size'] ?? 1,
                    'overage_cap' => $q['overage_cap'] ?? null,
                    'rate_limit_per_min' => $q['rate_limit_per_min'] ?? null,
                ],
            );
        }

        AuditLogger::record('plan.create', $plan, [
            'code' => $plan->code,
            'is_public' => $plan->is_public,
            'quotas_count' => count($quotas),
        ]);

        return response()->json(
            $plan->load('planFeatureQuotas.feature:id,code,name,unit')->loadCount('subscriptions'),
            201,
        );
    }

    /** PUT /admin/plans/{plan} — 不可改 code(避免破壞既有引用)。 */
    public function update(Request $request, Plan $plan): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'price_monthly' => ['sometimes', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'status' => ['sometimes', 'in:active,archived'],
            'is_public' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['currency'])) {
            $data['currency'] = strtoupper((string) $data['currency']);
        }

        $plan->fill($data)->save();
        AuditLogger::record('plan.update', $plan, ['changed' => array_keys($data)]);

        return response()->json(
            $plan->load('planFeatureQuotas.feature:id,code,name,unit')->loadCount('subscriptions')
        );
    }

    /**
     * DELETE /admin/plans/{plan} — 封存(有訂閱引用,不硬刪;FK restrict)。
     * 封存語意:此後不接新訂閱、不可被轉入(見 SubscriptionController #6/#7);
     * 既有訂閱維持原方案沿用(grandfather),不強制搬遷。
     */
    public function destroy(Plan $plan): JsonResponse
    {
        $plan->update(['status' => 'archived']);
        AuditLogger::record('plan.archive', $plan);

        return response()->json($plan);
    }
}
