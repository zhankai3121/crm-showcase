<?php

namespace App\Http\Controllers\Member;

use App\Http\Controllers\Controller;
use App\Services\DiscordReporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * 會員自助前端(front-member)把瀏覽器錯誤回報過來。
 * 寫進 frontend.log 留底,並依 front-member 開關轉送 Discord。
 */
class ClientErrorController extends Controller
{
    /** POST /member/client-errors */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'level' => ['nullable', 'in:error,warning,info'],
            'message' => ['required', 'string', 'max:2000'],
            'url' => ['nullable', 'string', 'max:500'],
            'stack' => ['nullable', 'string', 'max:4000'],
        ]);

        $level = $data['level'] ?? 'error';
        $context = array_filter([
            'url' => $data['url'] ?? null,
            'stack' => $data['stack'] ?? null,
            'member_id' => $request->user()?->id,
        ]);

        Log::channel('frontend')->log($level, '[front-member] '.$data['message'], $context);
        DiscordReporter::report('front-member', $level, $data['message'], $context);

        return response()->json(['ok' => true], 202);
    }
}
