<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Services\JobStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 查非同步結果(CONTRACTS §4)。GET /v1/jobs/{job_id} → { status, result? }。
 * 擁有權:job 綁發起的 api_key;非本 key 的 job 一律當 404(不洩漏他人結果 / 存在性)。
 */
class JobController extends Controller
{
    public function __construct(private readonly JobStore $jobs) {}

    public function show(Request $request, string $job): JsonResponse
    {
        /** @var array<string,mixed> $snap */
        $snap = $request->attributes->get('snapshot');

        $state = $this->jobs->get($job);
        if ($state === null || ($state['api_key_id'] ?? null) !== (int) $snap['api_key_id']) {
            return response()->json(['error' => 'job_not_found'], 404);
        }

        unset($state['api_key_id']);   // 內部歸屬,不回給客戶端

        return response()->json($state);
    }
}
