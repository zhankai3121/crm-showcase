<?php

namespace App\Services\Payment;

use RuntimeException;

/** 金流 Webhook 簽章驗證失敗(CheckMacValue / TradeSha 不符或欄位不完整)。 */
class InvalidWebhookSignatureException extends RuntimeException {}
