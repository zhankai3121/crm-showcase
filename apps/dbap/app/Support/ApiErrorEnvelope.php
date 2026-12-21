<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 統一錯誤契約(04-後端 C4.3 / BE-43):
 *
 *   { "error": { "code", "message", "request_id", "details" } }
 *
 * 三個規則:
 *   - code 穩定、可查、可翻譯;message 是能直接給使用者看的友善句子。
 *   - request_id 讓客服憑使用者截圖上的碼撈到完整日誌。
 *   - 正式環境不吐技術細節(檔案路徑 / SQL / 堆疊 / 框架版本)——5xx 一律換成通用句子。
 *
 * 相容性:同時保留頂層 message 與 errors,舊前端與 Laravel 慣例(422 的 errors)照常運作。
 */
final class ApiErrorEnvelope
{
    /** HTTP 狀態 → 預設錯誤碼。控制器要更精確的碼時自己丟 ApiException。 */
    private const CODES = [
        400 => 'BAD_REQUEST',
        401 => 'UNAUTHENTICATED',
        402 => 'PAYMENT_REQUIRED',
        403 => 'FORBIDDEN',
        404 => 'NOT_FOUND',
        405 => 'METHOD_NOT_ALLOWED',
        409 => 'CONFLICT',
        410 => 'GONE',
        413 => 'PAYLOAD_TOO_LARGE',
        419 => 'CSRF_TOKEN_MISMATCH',
        422 => 'VALIDATION_FAILED',
        423 => 'LOCKED',
        429 => 'RATE_LIMITED',
        503 => 'SERVICE_UNAVAILABLE',
    ];

    /** 5xx 給使用者看的通用訊息(真正的原因只進 log)。 */
    public const SERVER_MESSAGE = '系統暫時無法處理這個請求,請稍後再試。';

    public static function codeFor(int $status): string
    {
        return self::CODES[$status] ?? ($status >= 500 ? 'SERVER_ERROR' : 'ERROR');
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function make(
        Request $request,
        int $status,
        string $message,
        ?string $code = null,
        array $details = [],
    ): JsonResponse {
        $code ??= self::codeFor($status);
        if ($status >= 500) {
            $message = config('app.debug') ? $message : self::SERVER_MESSAGE;
        }

        $payload = [
            'error' => [
                'code' => $code,
                'message' => $message,
                'request_id' => RequestId::get($request),
                'details' => (object) $details,
            ],
            // 相容既有前端 / Laravel 慣例
            'message' => $message,
        ];
        if ($details !== []) {
            $payload['errors'] = $details;
        }

        return response()->json($payload, $status);
    }

    /** 把「控制器直接回的」錯誤回應補成同一個信封(例如 response()->json(['message'=>…], 422))。 */
    public static function wrap(Request $request, JsonResponse $response): JsonResponse
    {
        /** @var array<string, mixed>|null $data */
        $data = $response->getData(true);
        if (! is_array($data) || array_key_exists('error', $data)) {
            return $response;
        }

        $status = $response->getStatusCode();
        /** @var array<string, mixed> $details */
        $details = is_array($data['errors'] ?? null) ? $data['errors'] : [];

        $wrapped = self::make(
            $request,
            $status,
            is_string($data['message'] ?? null) ? $data['message'] : self::codeFor($status),
            is_string($data['code'] ?? null) ? $data['code'] : null,
            $details,
        );
        $wrapped->headers->add($response->headers->all());

        return $wrapped;
    }
}
