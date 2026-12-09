<?php

namespace App\Exceptions;

use App\Support\RateLimiterStore;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The rate limiter couldn't read or count a hit because its database cache was
 * contended (RateLimiterStore). Before the controller runs it answers 409 in
 * words, so the request is never served uncounted. After the controller, the
 * throttle middleware's header read catches it and leaves the header out
 * (App\Http\Middleware\ThrottleRequests), so finished work never answers 409.
 */
class RateLimiterBusyException extends HttpResponseException
{
    public function __construct()
    {
        parent::__construct(response()->json(['message' => RateLimiterStore::BUSY_MESSAGE], 409));
    }
}
