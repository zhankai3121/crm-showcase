<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\Subscription;
use App\Models\UsageRecord;
use App\Services\ActivityLogger;
use App\Services\AuditLogger;
use App\Services\EntitlementService;
use App\Services\NotificationService;
use App\Support\Pagination;
use App\Support\SessionRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * 客戶管理(REQUIREMENTS §5 客戶管理)。列表 + 篩選、詳情聚合、新增/編輯、狀態變更。
 */
class MemberController extends Controller
{
    public function __construct(private readonly EntitlementService $entitlements) {}

    /** GET /admin/members?q=&status=&tag=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $members = Member::query()
            ->when($request->string('q')->toString(), function ($query, $q): void {
                $query->where(fn ($w) => $w->where('name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('company', 'like', "%{$q}%"));
            })
            ->when($request->string('status')->toString(), fn ($query, $s) => $query->where('status', $s))
            ->when($request->string('tag')->toString(), fn ($query, $t) => $query->whereJsonContains('tags', $t))
            ->withCount('subscriptions')
            ->latest()
            ->paginate(Pagination::perPage($request, 20));

        return response()->json($members);
    }

    /** POST /admin/members */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validateMember($request, creating: true);

        $member = Member::create([
            ...$data,
            'email_verified_at' => now(),
        ]);

        AuditLogger::record('member.create', $member, ['email' => $member->email]);
        ActivityLogger::record($member, 'note', '建立客戶');

        return response()->json($member, 201);
    }

    /** GET /admin/members/{member} — 單頁聚合(基本資料 + 訂閱 + 本期用量 vs 配額 + keys + 帳單 + 活動)。 */
    public function show(Member $member): JsonResponse
    {
        $member->load([
            'subscriptions.plan',
            'apiKeys:id,member_id,subscription_id,name,key_prefix,status,last_used_at,expires_at',
            'activities' => fn ($q) => $q->with('actor:id,name')->latest()->limit(50),
        ]);

        // 「目前訂閱」= 生效中的那筆,依 LIVE_STATUSES 的優先序挑(active > trialing > past_due)。
        // 只認 active 的話,試用中 / 催繳寬限內的客戶在後台看不到用量與帳單(P2-8)。
        $live = collect(Subscription::LIVE_STATUSES)
            ->map(fn (string $status) => $member->subscriptions->firstWhere('status', $status))
            ->filter()
            ->first();

        return response()->json([
            'member' => $member,
            'subscriptions' => $member->subscriptions,
            'api_keys' => $member->apiKeys,
            'activities' => $member->activities,
            'usage' => $live ? $this->usageVsQuota($live) : [],
            'invoices' => $live
                ? $live->invoices()->latest('period_start')->limit(12)->get()
                : [],
        ]);
    }

    /** PUT /admin/members/{member} */
    public function update(Request $request, Member $member): JsonResponse
    {
        $data = $this->validateMember($request, creating: false, member: $member);

        $member->fill($data)->save();

        AuditLogger::record('member.update', $member, ['changed' => array_keys($data)]);

        return response()->json($member);
    }

    /** PATCH /admin/members/{member}/status */
    public function updateStatus(Request $request, Member $member): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:lead,active,suspended,churned'],
        ]);

        $from = $member->status;
        $member->update(['status' => $data['status']]);

        // 停權要當場生效:不撤 session 的話,對方手上那組 cookie 一直有效到過期(SEC-11)。
        $killed = $data['status'] === 'active' ? 0 : SessionRegistry::flushFor('member', $member->id);

        // 權益快照也要當場跟上:否則停權會員手上的 API 金鑰照樣能呼叫 api、繼續累積用量與計費,
        // 與前端確認框對管理員的承諾相反(P0-1)。復權同理(快照重新寫回)。
        $this->entitlements->refreshMember($member);

        AuditLogger::record('member.status_change', $member, ['from' => $from, 'to' => $data['status'], 'sessions_revoked' => $killed]);
        ActivityLogger::record($member, 'status_change', "狀態 {$from} → {$data['status']}", ['from' => $from, 'to' => $data['status']]);

        return response()->json($member);
    }

    /**
     * POST /admin/members/{member}/reset-password
     * 管理員代會員重置密碼:產生臨時密碼,設 must_change_password=true(會員首登須自改)。
     * 撤銷該會員所有現有 session(舊登入失效)。明文只在此回應回傳一次,供管理員複製轉交。
     */
    public function resetPassword(Member $member): JsonResponse
    {
        $temp = Str::password(12, letters: true, numbers: true, symbols: false);

        $member->forceFill([
            'password' => $temp,                  // 'hashed' cast 自動雜湊
            'must_change_password' => true,
        ])->save();

        $killed = SessionRegistry::flushFor('member', $member->id);   // 撤銷所有現有 session(舊登入即失效)

        AuditLogger::record('member.reset_password', $member, ['email' => $member->email, 'sessions_revoked' => $killed]);
        ActivityLogger::record($member, 'note', '管理員重置登入密碼');

        NotificationService::notifyMember($member, 'member.password_reset', '您的登入密碼已重置', [
            '管理員已為您重置登入密碼。',
            "臨時密碼:{$temp}",
            '為了安全,首次登入後系統會要求您立即設定新密碼。',
        ]);

        return response()->json(['password' => $temp]);
    }

    /**
     * 本期用量 vs 配額(每 feature)。聚合 active 訂閱本期 success 用量,對照方案內含額度。
     *
     * @return array<int, array<string, mixed>>
     */
    private function usageVsQuota(Subscription $subscription): array
    {
        $subscription->loadMissing('plan.planFeatureQuotas.feature');
        $plan = $subscription->plan;
        if ($plan === null) {
            return [];
        }

        // 半開區間 [start, end),與 BillingService::overageAmount 一致(避免落在 period_end 那刻的用量兩處算法不同)。
        $used = UsageRecord::query()
            ->where('subscription_id', $subscription->id)
            ->where('status', 'success')
            ->where('occurred_at', '>=', $subscription->current_period_start)
            ->where('occurred_at', '<', $subscription->current_period_end)
            ->selectRaw('feature_id, sum(units) as units')
            ->groupBy('feature_id')
            ->pluck('units', 'feature_id');

        $rows = [];
        foreach ($plan->planFeatureQuotas as $quota) {
            $feature = $quota->feature;
            if ($feature === null) {
                continue;
            }
            $rows[] = [
                'feature' => $feature->code,
                'unit' => $feature->unit,
                'used' => (int) ($used[$quota->feature_id] ?? 0),
                'included_quota' => $quota->included_quota,
                'overage_allowed' => $quota->overage_unit_price !== null,
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateMember(Request $request, bool $creating, ?Member $member = null): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'email' => [$creating ? 'required' : 'sometimes', 'email', 'max:255', 'unique:members,email'.($member === null ? '' : ','.$member->id)],
            'company' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'in:lead,active,suspended,churned'],
            'tax_id' => ['nullable', 'string', 'max:20'],
            'invoice_type' => ['sometimes', 'in:b2c,b2b'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:50'],
            'notes' => ['nullable', 'string'],
        ]);
    }
}
