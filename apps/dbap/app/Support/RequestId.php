<?php

namespace App\Support;

use App\Http\Middleware\AssignRequestId;
use Illuminate\Http\Request;

final class RequestId
{
    /** 取本次請求的 id;沒有中介層跑過(例如 console)時回空字串。 */
    public static function get(?Request $request = null): string
    {
        $request ??= request();

        return (string) $request->attributes->get(AssignRequestId::ATTRIBUTE, '');
    }
}
