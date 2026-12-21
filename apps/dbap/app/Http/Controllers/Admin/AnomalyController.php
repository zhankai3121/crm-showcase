<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AnomalyEvent;
use App\Services\AuditLogger;
use App\Support\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * 異常事件檢視 / 處置(#9)。列表 + 篩選、標記已解決。掛 audit.view。
 */
class AnomalyController extends Controller
{
    /** GET /admin/anomalies?type=&severity=&resolved=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $events = AnomalyEvent::query()
            ->with('apiKey:id,member_id,key_prefix,status')
            ->when($request->string('type')->toString(), fn ($q, $t) => $q->where('type', $t))
            ->when($request->string('severity')->toString(), fn ($q, $s) => $q->where('severity', $s))
            ->when($request->has('resolved'), function ($q) use ($request): void {
                $request->boolean('resolved') ? $q->whereNotNull('resolved_at') : $q->whereNull('resolved_at');
            })
            ->latest()
            ->paginate(Pagination::perPage($request, 20));

        return response()->json($events);
    }

    /** POST /admin/anomalies/{anomaly}/resolve — 標記已解決(冪等)。 */
    public function resolve(AnomalyEvent $anomaly): JsonResponse
    {
        if ($anomaly->resolved_at === null) {
            $anomaly->update(['resolved_at' => Carbon::now()]);
            AuditLogger::record('anomaly.resolve', $anomaly, ['type' => $anomaly->type]);
        }

        return response()->json($anomaly);
    }
}
