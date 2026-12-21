<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Services\DiscordReporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 統一報錯入口(X-Internal-Token 保護)。其他服務(api、未來 worker)把錯誤打這裡,
 * 由 dbap 一手掌管「開關 / 等級門檻 / 節流 / 送 Discord」。dbap 是 system_settings 的唯一讀者。
 */
class ReportController extends Controller
{
    /** POST /internal/report */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'in:'.implode(',', DiscordReporter::SOURCES)],
            'level' => ['nullable', 'in:debug,info,notice,warning,error,critical,alert,emergency'],
            'message' => ['required', 'string', 'max:2000'],
            'context' => ['nullable', 'array'],
        ]);

        $queued = DiscordReporter::report(
            $data['source'],
            $data['level'] ?? 'error',
            $data['message'],
            $data['context'] ?? [],
        );

        return response()->json(['queued' => $queued], 202);
    }
}
