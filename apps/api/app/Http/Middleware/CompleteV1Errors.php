<?php

namespace App\Http\Middleware;

use App\Support\V1Error;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 控制器直接回的 `{"error": "<code>"}` 補上 message 與 request_id(見 V1Error)。 */
class CompleteV1Errors
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response instanceof JsonResponse && $response->getStatusCode() >= 400) {
            return V1Error::complete($request, $response);
        }

        return $response;
    }
}
