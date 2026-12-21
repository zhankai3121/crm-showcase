<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 帶穩定錯誤碼的業務例外。控制器 / Service 丟這個,錯誤契約(C4.3)就會帶上 code,
 * 前端與客服可以據碼分流,而不是比對中文字串。
 */
class ApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
