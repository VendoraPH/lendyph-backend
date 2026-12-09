<?php

namespace App\Http\Middleware;

use App\Exceptions\RateLimiterBusyException;
use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests as FrameworkThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * The framework's throttle, bound in its place (AppServiceProvider), so routes,
 * the priority list and withoutMiddleware() keep naming the framework class.
 *
 * Count first, then check. The framework reads each counter, refuses at the
 * limit, and only then counts the hit, so tries sent at the same moment all
 * read the count from before any of them landed and all went on: a burst of
 * sign-ins got as many password checks as the server handled at once, not the
 * limit (security review, 2026-12-09). Here each limit's hit is counted by the
 * store's atomic increment, and the try is refused (429, with Retry-After)
 * when the count it got back is above the limit. Every try gets a count of its
 * own, so at most the limit's tries in a window go on, however many arrive
 * together. This holds for every named limiter and every `throttle:` route.
 *
 * - First, every limit is read. A try that finds any limit already full (its
 *   count at or over the limit, with its window still open) is refused and
 *   counts nowhere, as before. So a full address or deployment-wide limit
 *   never spends the per-person limits listed ahead of it (a member's sign-in,
 *   a mobile's codes, a staff credential), and a full daily limit answers
 *   with its own refusal (Linda's `daily_limit`) without spending the
 *   minute's.
 * - Then the limits are counted in the order the limiter lists them, and the
 *   first one over its limit refuses the try; the limits after it don't count
 *   it. Only tries that read the limits before a burst filled them get here,
 *   and the increments decide those.
 * - A refused try that was counted keeps its count, but the window's end
 *   doesn't move: the timer is set only with a new counter
 *   (DatabaseRateLimiter), never by a try into an open window.
 * - A counter is never reset by a try: a reset between two tries could drop
 *   the other's hit. A counter whose timer is gone isn't read as full.
 * - A limit with an `after` callback counts only once the response is known,
 *   so it is read before the controller and counted after, as the framework
 *   does. No limiter here uses one.
 *
 * After the controller has run, the throttle reads the counter again for
 * X-RateLimit-Remaining. A contended read there (RateLimiterStore) must never
 * answer 409: the work is done, and a retried Record Payment would be recorded
 * twice. The hit was already counted before the controller, so the header is
 * left out instead.
 */
class ThrottleRequests extends FrameworkThrottleRequests
{
    protected function handleRequest($request, Closure $next, array $limits)
    {
        foreach ($limits as $limit) {
            if ($this->isFull($limit->key, $limit->maxAttempts)) {
                throw $this->buildException($request, $limit->key, $limit->maxAttempts, $limit->responseCallback);
            }
        }

        foreach ($limits as $limit) {
            if (! $limit->afterCallback && $this->limiter->increment($limit->key, $limit->decaySeconds) > $limit->maxAttempts) {
                throw $this->buildException($request, $limit->key, $limit->maxAttempts, $limit->responseCallback);
            }
        }

        $response = $next($request);

        foreach ($limits as $limit) {
            if ($limit->afterCallback && ($limit->afterCallback)($response)) {
                $this->limiter->hit($limit->key, $limit->decaySeconds);
            }

            $response = $this->addHeaders(
                $response,
                $limit->maxAttempts,
                $this->calculateRemainingAttempts($limit->key, $limit->maxAttempts)
            );
        }

        return $response;
    }

    /** Whether the limit's window is open and already holds its limit's tries. */
    private function isFull(string $key, int $maxAttempts): bool
    {
        return $this->limiter->attempts($key) >= $maxAttempts && $this->limiter->availableIn($key) > 0;
    }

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
