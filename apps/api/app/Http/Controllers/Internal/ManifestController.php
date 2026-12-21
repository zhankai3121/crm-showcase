<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Modules\ModuleRegistry;
use Illuminate\Http\JsonResponse;

/**
 * 功能註冊來源(CONTRACTS §2.3)。dbap features:sync 拉這支去 upsert features。
 */
class ManifestController extends Controller
{
    public function __construct(private readonly ModuleRegistry $registry) {}

    /** GET /internal/features/manifest(X-Internal-Token 保護)。 */
    public function index(): JsonResponse
    {
        return response()->json($this->registry->manifests());
    }
}
