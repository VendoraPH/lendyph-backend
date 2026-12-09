<?php

namespace App\Support;

use App\Exceptions\RateLimiterBusyException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Log;

/**
 * The rate limiter, when it counts in the database cache (RateLimiterStore).
 *
 * The framework's increment adds the counter row, then increments it. Two
 * races sit between those steps, and the store's deadlock pauses widen them:
 *
 * - another request's read deletes the row once it has expired, so the
 *   increment finds no row and returns false: the hit would go uncounted;
 * - its final put, which restarts a counter that has lost its expiry on stores
 *   where keys expire on their own, can overwrite a parallel request's
 *   increment. A database row always keeps the expiry its add set, so the put
 *   is left out here.
 *
 * A count below the amount is a failed try: the add and the increment run
 * again, up to RateLimiterStore::MAX_TRIES, and a hit still uncounted answers
 * 409. A request is never served uncounted.
 */
final class DatabaseRateLimiter extends RateLimiter
{
    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        $key = $this->cleanRateLimiterKey($key);

        for ($try = 1; ; $try++) {
            $this->cache->add($key.':timer', $this->availableAt($decaySeconds), $decaySeconds);
            $this->cache->add($key, 0, $decaySeconds);

            $hits = (int) $this->cache->increment($key, $amount);

            if ($hits >= $amount) {
                return $hits;
            }

            if ($try >= RateLimiterStore::MAX_TRIES) {
                Log::warning('Rate limiter could not count a hit: answered 409.', ['tries' => $try]);

                throw new RateLimiterBusyException;
            }
        }
    }
}
