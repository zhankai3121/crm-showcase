<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NotificationLog;
use App\Support\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 發信紀錄檢視(#11)。後台查詢寄給會員的通知結果(sent/failed)。掛 audit.view。
 */
class NotificationLogController extends Controller
{
    /** GET /admin/notification-logs?member_id=&event=&status=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $logs = NotificationLog::query()
            ->with('member:id,name,email')
            ->when($request->integer('member_id'), fn ($q, $id) => $q->where('member_id', $id))
            ->when($request->string('event')->toString(), fn ($q, $e) => $q->where('event', $e))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->latest()
            ->paginate(Pagination::perPage($request, 20));

        return response()->json($logs);
    }
}
