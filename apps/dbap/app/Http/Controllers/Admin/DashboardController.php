<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AnomalyEvent;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\UsageRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * 儀表板總覽(REQUIREMENTS §5 儀表板,MVP 簡版)。
 * 活躍訂閱、本月營收、本月用量、待處理項、近期異常。
 */
class DashboardController extends Controller
{
    /** GET /admin/dashboard */
    public function index(): JsonResponse
    {
        $monthStart = Carbon::now()->startOfMonth();

        $usage = UsageRecord::query()
            ->where('status', 'success')
            ->where('occurred_at', '>=', $monthStart)
            ->selectRaw('feature_id, sum(units) as units')
            ->with('feature:id,code,unit')
            ->groupBy('feature_id')
            ->get()
            ->map(fn ($r) => [
                'feature' => $r->feature?->code,
                'unit' => $r->feature?->unit,
                'units' => (int) $r->units,
            ]);

        return response()->json([
            'active_subscriptions' => Subscription::where('status', 'active')->count(),
            // 多幣別(鐵則6):不同幣別不能相加,依 currency 分組各回一筆字串金額(不轉 float)。
            'mtd_revenue' => Invoice::query()
                ->whereIn('status', ['issued', 'paid'])
                ->where('issued_at', '>=', $monthStart)
                ->selectRaw('currency, sum(total_amount) as total_amount')
                ->groupBy('currency')
                ->get()
                ->map(fn ($r) => ['currency' => $r->currency, 'amount' => $r->total_amount])
                ->all(),
            'mtd_usage' => $usage,
            'pending' => [
                'past_due_subscriptions' => Subscription::where('status', 'past_due')->count(),
                'draft_invoices' => Invoice::where('status', 'draft')->count(),
            ],
            'recent_anomalies' => AnomalyEvent::whereNull('resolved_at')
                ->latest()
                ->limit(5)
                ->get(),
        ]);
    }
}
