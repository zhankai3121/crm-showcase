<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Feature;
use App\Models\Plan;
use App\Services\AuditLogger;
use App\Services\EntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * 功能註冊(REQUIREMENTS §5 功能與配額)。檢視 api 同步來的 manifest、啟用/停用/beta、觸發重新同步。
 */
class FeatureController extends Controller
{
    public function __construct(private readonly EntitlementService $entitlements) {}

    /** GET /admin/features */
    public function index(): JsonResponse
    {
        return response()->json(
            Feature::withCount('planFeatureQuotas')->orderBy('code')->get()
        );
    }

    /**
     * POST /admin/features — 管理員手動註冊供訂閱的服務 / 功能模組。
     * 日後 api 實作同 code 模組時,features:sync 會以 code upsert 無縫接軌 manifest。
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9_-]*$/', 'unique:features,code'],
            'name' => ['required', 'string', 'max:255'],
            'unit' => ['required', 'in:characters,minutes,requests,one_time'],
            'mode' => ['required', 'in:sync,async'],
            'status' => ['sometimes', 'in:active,disabled,beta'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $manifest = ['source' => 'manual'];
        if (isset($data['description']) && trim((string) $data['description']) !== '') {
            $manifest['description'] = trim((string) $data['description']);
        }

        $feature = Feature::create([
            'code' => $data['code'],
            'name' => $data['name'],
            'unit' => $data['unit'],
            'mode' => $data['mode'],
            'status' => $data['status'] ?? 'active',
            'manifest' => $manifest,
        ])->loadCount('planFeatureQuotas');

        AuditLogger::record('feature.create', $feature, [
            'code' => $feature->code,
            'unit' => $feature->unit,
            'mode' => $feature->mode,
        ]);

        return response()->json($feature, 201);
    }

    /** PATCH /admin/features/{feature} — 改狀態(active/disabled/beta)、顯示名或說明。 */
    public function update(Request $request, Feature $feature): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', 'in:active,disabled,beta'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $statusChanged = isset($data['status']) && $data['status'] !== $feature->status;
        if (array_key_exists('description', $data)) {
            $manifest = $feature->manifest ?? [];
            $desc = $data['description'] !== null ? trim((string) $data['description']) : '';
            if ($desc === '') {
                unset($manifest['description']);
            } else {
                $manifest['description'] = $desc;
            }
            $feature->manifest = $manifest === [] ? null : $manifest;
            unset($data['description']);
        }

        $feature->fill($data)->save();

        // 停用/啟用會改變 buildSnapshot 的 features map → 刷新引用此功能的所有方案快照。
        if ($statusChanged) {
            Plan::whereHas('planFeatureQuotas', fn ($q) => $q->where('feature_id', $feature->id))
                ->get()
                ->each(fn (Plan $plan) => $this->entitlements->refreshPlan($plan));
        }

        AuditLogger::record('feature.update', $feature, ['changed' => array_keys($data)]);

        return response()->json($feature);
    }

    /** POST /admin/features/sync — 重新從 api 拉 manifest(CONTRACTS §2.3)。 */
    public function sync(): JsonResponse
    {
        $exit = Artisan::call('features:sync');
        AuditLogger::record('feature.sync', null, ['exit' => $exit]);

        return response()->json([
            'exit' => $exit,
            'output' => trim(Artisan::output()),
            'features' => Feature::orderBy('code')->get(),
        ], $exit === 0 ? 200 : 502);
    }
}
