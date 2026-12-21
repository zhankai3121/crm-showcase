<?php

namespace App\Support\Broker;

use RuntimeException;

/**
 * broker 身分無法登入 / 綁定。$reason 是穩定代碼:callback 以 ?broker_error=<代碼> 帶回前端,
 * 前端自己對應文案(URL 裡不放句子);解除綁定走 JSON,用 message() 的句子。
 */
class LinkRefused extends RuntimeException
{
    public const MANUAL_LINK_REQUIRED = 'MANUAL_LINK_REQUIRED';

    public const NO_ACCOUNT = 'NO_ACCOUNT';

    public const INACTIVE = 'INACTIVE';

    public const LINKED_TO_ANOTHER_MEMBER = 'LINKED_TO_ANOTHER_MEMBER';

    public const MEMBER_HAS_ANOTHER_LINK = 'MEMBER_HAS_ANOTHER_LINK';

    public const INCOMPLETE_IDENTITY = 'INCOMPLETE_IDENTITY';

    public const UNVERIFIED_EMAIL = 'UNVERIFIED_EMAIL';

    public const LAST_SIGN_IN_METHOD = 'LAST_SIGN_IN_METHOD';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
