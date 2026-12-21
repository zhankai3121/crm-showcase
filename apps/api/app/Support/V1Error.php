<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 對外公開 API(v1)的錯誤形狀。
 *
 * CONTRACTS §4 已經凍結 `{"error": "<code>"}` 這個欄位型別,訂閱戶可能已經在比對它——
 * 所以這裡採「加法變更」(C4.1 版本策略):維持 error 是字串代碼,額外補上
 *   - message:可直接顯示的友善句子
 *   - request_id:對應後端日誌,回報問題時憑它查
 * 要改成物件信封得等 /v2。
 */
final class V1Error
{
    /** 代碼字典:對外穩定的 code → 給人看的訊息。 */
    private const MESSAGES = [
        'missing_api_key' => '請在 Authorization 標頭帶上 API 金鑰。',
        'invalid_api_key' => 'API 金鑰無效或已撤銷。',
        'api_key_expired' => 'API 金鑰已到期,請改用新的金鑰。',
        'subscription_inactive' => '訂閱目前不是生效狀態。',
        'feature_unknown' => '沒有這個功能。',
        'feature_not_in_plan' => '目前方案不含這個功能。',
        'ip_not_allowed' => '來源 IP 不在這把金鑰的白名單內。',
        'rate_limited' => '呼叫太頻繁,請稍後再試。',
        'quota_exceeded' => '本期配額(含超量上限)已用盡。',
        'job_not_found' => '找不到這個工作。',
        'upstream_unavailable' => '暫時無法確認訂閱資格(控制平面不可用),請稍後重試。',
        'payload_too_large' => '請求內容超過 1 MB 上限。',
        'invalid_input' => '輸入內容不符合這個功能的格式,請見 details。',
        'server_error' => '系統暫時無法處理這個請求,請稍後再試。',
    ];

    public static function message(string $code): string
    {
        return self::MESSAGES[$code] ?? self::MESSAGES['server_error'];
    }

    /** @param  array<string, mixed>  $extra */
    public static function make(Request $request, string $code, int $status, array $extra = []): JsonResponse
    {
        return response()->json([
            'error' => $code,
            'message' => self::message($code),
            'request_id' => RequestId::get($request),
            ...$extra,
        ], $status);
    }

    /** 補完控制器直接回的錯誤(只有 error 代碼那種)。 */
    public static function complete(Request $request, JsonResponse $response): JsonResponse
    {
        /** @var array<string, mixed>|null $data */
        $data = $response->getData(true);
        if (! is_array($data) || ! is_string($data['error'] ?? null)) {
            return $response;
        }

        $data['message'] ??= self::message($data['error']);
        $data['request_id'] = RequestId::get($request);
        $response->setData($data);

        return $response;
    }
}
