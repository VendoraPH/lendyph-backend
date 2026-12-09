<?php

namespace App\Http\Middleware;

use App\Exceptions\RateLimiterBusyException;
use Illuminate\Routing\Middleware\ThrottleRequests as FrameworkThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * The framework's throttle, bound in its place (AppServiceProvider), so routes,
 * the priority list and withoutMiddleware() keep naming the framework class.
 *
 * After the controller has run, the throttle reads the counter again for
 * X-RateLimit-Remaining. A contended read there (RateLimiterStore) must never
 * answer 409: the work is done, and a retried Record Payment would be recorded
 * twice. The hit was already counted before the controller, so the header is
 * left out instead. No limiter here counts after the controller (`after`).
 */
class ThrottleRequests extends FrameworkThrottleRequests
{
    protected function calculateRemainingAttempts($key, $maxAttempts, $retryAfter = null)
    {
        try {
            return parent::calculateRemainingAttempts($key, $maxAttempts, $retryAfter);
        } catch (RateLimiterBusyException) {
            return null;
        }
    }

    protected function getHeaders($maxAttempts, $remainingAttempts, $retryAfter = null, ?Response $response = null)
    {
        if ($remainingAttempts === null) {
            return [];
        }

        return parent::getHeaders($maxAttempts, $remainingAttempts, $retryAfter, $response);
    }
}
