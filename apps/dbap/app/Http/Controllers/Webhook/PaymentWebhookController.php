<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Services\Payment\InvalidWebhookSignatureException;
use App\Services\Payment\MockPaymentGateway;
use App\Services\Payment\PaymentWebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * 外部金流 Server-to-Server Webhook 接收端點(ROADMAP §3.3)。
 *
 * 不經 CSRF、不經 session,但有:
 *   1. 閘道開關檢查(mock 未啟用 → 404)
 *   2. 簽章驗證(CheckMacValue / TradeSha,不符 → 400 + 稽核)
 *   3. 冪等保護(payment_webhook_events 唯一鍵,重送 → 200 duplicate)
 *   4. IP 限流(throttle:payment-webhook)
 */
class PaymentWebhookController extends Controller
{
    public function __construct(private readonly PaymentWebhookProcessor $processor) {}

    /** POST /webhooks/payment/{gateway} */
    public function handle(Request $request, string $gateway): JsonResponse
    {
        if ($gateway === MockPaymentGateway::CODE && ! MockPaymentGateway::isEnabled()) {
            abort(404);
        }

        try {
            $result = $this->processor->process($gateway, $request->all());
        } catch (InvalidArgumentException) {
            abort(404);
        } catch (InvalidWebhookSignatureException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 400);
        } catch (RuntimeException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            ...$result,
        ]);
    }
}
