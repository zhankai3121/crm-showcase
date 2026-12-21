<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\AuditLogger;
use App\Services\PermissionCatalog;
use App\Support\SessionRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * 子管理員管理(owner only,見 routes role:owner)。
 * owner = 超管不可被改/停用;子管理員 = 無角色、只持有逐項權限。
 */
class AgentController extends Controller
{
    /** GET /admin/agents — 子管理員清單(排除最高管理員 owner 自己,不顯示)。 */
    public function index(): JsonResponse
    {
        $agents = Agent::with('roles:id,name', 'permissions:id,name')
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'owner'))
            ->orderBy('id')
            ->get()
            ->map(fn (Agent $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'email' => $a->email,
                'status' => $a->status,
                'is_owner' => $a->hasRole('owner'),
                'must_change_credentials' => (bool) $a->must_change_credentials,
                'permissions' => $a->permissions->pluck('name'),
                'created_at' => $a->created_at,
            ]);

        return response()->json($agents);
    }

    /** GET /admin/agents/catalog — 權限矩陣 + 範本(前端畫權限編輯器用)。 */
    public function catalog(): JsonResponse
    {
        return response()->json(PermissionCatalog::forFront());
    }

    /** POST /admin/agents — 新增子管理員。初始密碼由 owner 給,首次登入強制改帳密。 */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'account' => ['required', 'string', 'max:255', 'unique:agents,email'],
            'password' => ['required', 'string', 'min:8'],
            'permissions' => ['array'],
            'permissions.*' => ['string', Rule::in(PermissionCatalog::all())],
        ]);

        $agent = Agent::create([
            'name' => $data['name'],
            'email' => $data['account'],
            'password' => $data['password'],
            'must_change_credentials' => true,   // 首次登入逼改帳密
            'status' => 'active',
        ]);
        $agent->syncPermissions($data['permissions'] ?? []);

        AuditLogger::record('agent.create', $agent, [
            'account' => $agent->email,
            'permissions' => $data['permissions'] ?? [],
        ]);

        return response()->json($this->show($agent), 201);
    }

    /** PUT /admin/agents/{agent}/permissions — 調整子管理員權限。 */
    public function updatePermissions(Request $request, Agent $agent): JsonResponse
    {
        if ($agent->hasRole('owner')) {
            throw ValidationException::withMessages(['agent' => ['owner 為超級管理員,權限不可調整。']]);
        }

        $data = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in(PermissionCatalog::all())],
        ]);

        $agent->syncPermissions($data['permissions']);

        AuditLogger::record('agent.permissions', $agent, ['permissions' => $data['permissions']]);

        return response()->json($this->show($agent));
    }

    /** PATCH /admin/agents/{agent}/status — 啟用 / 停用。停用即撤銷其所有 token。 */
    public function updateStatus(Request $request, Agent $agent): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:active,disabled'],
        ]);

        if ($agent->id === $request->user()?->getAuthIdentifier()) {
            throw ValidationException::withMessages(['status' => ['不可變更自己的啟用狀態。']]);
        }
        if ($agent->hasRole('owner')) {
            throw ValidationException::withMessages(['status' => ['owner 不可被停用。']]);
        }

        $agent->update(['status' => $data['status']]);
        $killed = 0;
        if ($data['status'] === 'disabled') {
            $killed = SessionRegistry::flushFor('web', $agent->id);   // 立即踢出:session 要當場殺掉(SEC-11)
        }

        AuditLogger::record('agent.status', $agent, ['status' => $data['status'], 'sessions_revoked' => $killed]);

        return response()->json($this->show($agent));
    }

    /** @return array<string, mixed> */
    private function show(Agent $agent): array
    {
        $agent->load('permissions:id,name');

        return [
            'id' => $agent->id,
            'name' => $agent->name,
            'email' => $agent->email,
            'status' => $agent->status,
            'is_owner' => $agent->hasRole('owner'),
            'must_change_credentials' => (bool) $agent->must_change_credentials,
            'permissions' => $agent->permissions->pluck('name'),
            'created_at' => $agent->created_at,
        ];
    }
}
