<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 操作稽核檢視(REQUIREMENTS §5 存取與安全,MVP)。牽涉金流,必須可追。
 */
class AuditLogController extends Controller
{
    /** GET /admin/audit-logs?action=&actor_id=&target_type=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $logs = AuditLog::query()
            ->with('actor:id,name,email')
            ->when($request->string('action')->toString(), fn ($q, $a) => $q->where('action', 'like', "%{$a}%"))
            ->when($request->integer('actor_id'), fn ($q, $id) => $q->where('actor_id', $id))
            ->when($request->string('target_type')->toString(), fn ($q, $t) => $q->where('target_type', $t))
            ->latest()
            ->paginate(Pagination::perPage($request, 50));

        return response()->json($logs);
    }
}
