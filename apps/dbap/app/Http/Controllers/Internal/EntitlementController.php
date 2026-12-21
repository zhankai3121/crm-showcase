<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Services\EntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 查資格 fallback(CONTRACTS §2.1)。
 * api 快取 miss 時打這支:回權益快照 JSON,且 dbap 順手回寫 Redis ent:{key_hash}。
 */
class EntitlementController extends Controller
{
    public function __construct(private readonly EntitlementService $entitlements) {}

    /** GET /internal/entitlements/by-key?key_hash=<hash> */
    public function byKey(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'key_hash' => ['required', 'string'],
        ]);

        $snapshot = $this->entitlements->refreshByKeyHash($validated['key_hash']);

        if ($snapshot === null) {
            return response()->json(['error' => 'key_not_found'], 404);
        }

        return response()->json($snapshot);
    }
}
