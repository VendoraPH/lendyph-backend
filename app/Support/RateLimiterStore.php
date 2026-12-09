<?php

namespace App\Support;

use App\Exceptions\RateLimiterBusyException;
use Closure;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as RepositoryContract;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * The store the rate limiter counts in, when its cache is the database.
 *
 * Two requests in the same instant can deadlock on the `cache` table: the
 * limiter's `add` (INSERT IGNORE on a key another request is inserting or
 * deleting) and its `increment` (SELECT … FOR UPDATE, then UPDATE) take gap and
 * row locks InnoDB may pick a victim between (mcc.lendyph.com, 2026-11-27 and
 * 2026-12-01). The victim answered 500 for a request nothing was wrong with.
 *
 * Each store operation the limiter makes is retried here, on its own, after a
 * deadlock (SQLSTATE 40001, MySQL 1213): up to MAX_TRIES tries, with a random
 * 10–50 ms pause between them, and at most RateLimiterPauseBudget's 250 ms of
 * pauses in one request. Retrying one operation, not the limiter's whole hit,
 * is what keeps the count exact: each operation is a single statement or its
 * own transaction, so InnoDB rolled the deadlocked one back whole, and running
 * it again counts the hit once. An increment that finds its row gone is run
 * again by DatabaseRateLimiter. So every try still counts: sign-in throttling,
 * the Menu Visibility override's throttle, Linda's limits, the portal and public
 * application limiters and the receipt view cap never lose a hit to a deadlock.
 * A retry that succeeds is logged at info level (operation and tries only).
 *
 * It answers a 409 ("Too many requests at once; please try again."), never a
 * 500 and never a silent pass, when:
 *
 * - every try deadlocked, or the request's pause budget is spent;
 * - the lock wait timed out (MySQL 1205). That wait has already cost the
 *   request innodb_lock_wait_timeout (50 s by default), and another would most
 *   likely end in the web server's own timeout, so it is answered at once, as
 *   GeneratedNumberWrite answers one;
 * - the store's connection is inside a transaction. A deadlock rolls the whole
 *   outer transaction back in InnoDB, so a retry would write outside the
 *   transaction its caller thinks it is still in.
 *
 * Every hit is taken before the request's controller runs (no limiter here uses
 * an `after` callback). After the controller, the throttle reads the counter
 * once more for X-RateLimit-Remaining, and that read can still be contended
 * (it deletes an expired row): App\Http\Middleware\ThrottleRequests then
 * leaves the header out, so finished work never answers 409. Any other
 * database error is rethrown untouched.
 *
 * Scoped to the limiter's own copy of the cache repository (for()), so the
 * application's other cache reads and writes, and the cache driver itself, are
 * unchanged. A limiter on another driver (array, Redis) is left as it is.
 */
final class RateLimiterStore implements Store
{
    public const MAX_TRIES = 3;

    public const MIN_BACKOFF_MILLISECONDS = 10;

    public const MAX_BACKOFF_MILLISECONDS = 50;

    public const BUSY_MESSAGE = 'Too many requests at once; please try again.';

    private const DEADLOCK_SQLSTATE = '40001';

    private const DEADLOCK = 1213;

    private const LOCK_WAIT_TIMEOUT = 1205;

    public function __construct(private readonly DatabaseStore $store) {}

    /**
     * The cache the rate limiter should count in: a copy of `$cache` counting
     * through this store when it is database-backed, otherwise `$cache` itself.
     * The copy keeps the repository's config and event dispatcher, and the
     * shared repository the rest of the application uses keeps its own store.
     */
    public static function for(RepositoryContract $cache): RepositoryContract
    {
        if (! $cache instanceof Repository || ! $cache->getStore() instanceof DatabaseStore) {
            return $cache;
        }

        $limiterCache = clone $cache;
        $limiterCache->setStore(new self($limiterCache->getStore()));

        return $limiterCache;
    }

    public function get($key)
    {
        return $this->retrying(__FUNCTION__, fn () => $this->store->get($key));
    }

    public function many(array $keys)
    {
        return $this->retrying(__FUNCTION__, fn () => $this->store->many($keys));
    }

    public function put($key, $value, $seconds)
    {
        return $this->retrying(__FUNCTION__, fn () => $this->store->put($key, $value, $seconds));
    }

    public function putMany(array $values, $seconds)
    {
        return $this->retrying(__FUNCTION__, fn () => $this->store->putMany($values, $seconds));
    }

    /**
     * Repository::add() hands an add to the store when the store has one, so
     * the database's atomic INSERT IGNORE is kept.
     */
    public function add($key, $value, $seconds)
    {
        return $this->retrying(__FUNCTION__, fn () => $this->store->add($key, $value, $seconds));
    }

    public function increment($key, $value = 1)
    {
        return $this->retrying(__FUNCTION__, fn () => $this->store->increment($key, $value));
    }

    public function decrement($key, $value = 1)
    {
        return $this->retrying(__FUNCTION__, fn () => $this->store->decrement($key, $value));
    }

    public function forever($key, $value)
    {
        return $this->retrying(__FUNCTION__, fn () => $this->store->forever($key, $value));
    }

    public function touch($key, $seconds)
    {
        return $this->retrying(__FUNCTION__, fn () => $this->store->touch($key, $seconds));
    }

    public function forget($key)
    {
        return $this->retrying(__FUNCTION__, fn () => $this->store->forget($key));
    }

    public function flush()
    {
        return $this->retrying(__FUNCTION__, fn () => $this->store->flush());
    }

    public function getPrefix()
    {
        return $this->store->getPrefix();
    }

    /**
     * Run one store operation, trying it again after a deadlock.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $operation
     * @return TReturn
     *
     * @throws RateLimiterBusyException 409 when the operation can't get its locks
     */
    private function retrying(string $name, Closure $operation): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                $result = $operation();

                if ($try > 1) {
                    Log::info('Rate limiter cache contention: retried.', ['operation' => $name, 'tries' => $try]);
                }

                return $result;
            } catch (PDOException $e) {
                $error = self::driverError($e);

                if ($error === null || (! self::isDeadlock($error) && ! self::isLockWaitTimeout($error))) {
                    throw $e;
                }

                $deadlock = self::isDeadlock($error);

                $inTransaction = $this->store->getConnection()->transactionLevel() > 0;

                $pause = random_int(self::MIN_BACKOFF_MILLISECONDS, self::MAX_BACKOFF_MILLISECONDS);
                $retry = $deadlock && ! $inTransaction && $try < self::MAX_TRIES;
                $budgetSpent = $retry && ! Container::getInstance()->make(RateLimiterPauseBudget::class)->take($pause);

                if (! $retry || $budgetSpent) {
                    Log::warning('Rate limiter cache contention: answered 409.', [
                        'operation' => $name,
                        'tries' => $try,
                        'sqlstate' => (string) $error->getCode(),
                        'driver_code' => $error->errorInfo[1] ?? null,
                        'in_transaction' => $inTransaction,
                        'pause_budget_spent' => $budgetSpent,
                    ]);

                    throw new RateLimiterBusyException;
                }

                usleep($pause * 1000);
            }
        }
    }

    /**
     * The database's own error behind `$e`. Inside an open transaction Laravel
     * rethrows a deadlock or lock wait timeout from a nested transaction (the
     * store's increment runs in one) as a DeadlockException, with code 0 and no
     * errorInfo, and keeps the database's error as its previous exception; so
     * the chain is read until an error carrying the SQLSTATE or driver code.
     */
    private static function driverError(PDOException $e): ?PDOException
    {
        for ($error = $e; $error !== null; $error = $error->getPrevious()) {
            if ($error instanceof PDOException && (isset($error->errorInfo[1]) || (string) $error->getCode() === self::DEADLOCK_SQLSTATE)) {
                return $error;
            }
        }

        return null;
    }

    private static function isDeadlock(PDOException $e): bool
    {
        return (string) $e->getCode() === self::DEADLOCK_SQLSTATE || ($e->errorInfo[1] ?? null) === self::DEADLOCK;
    }

    private static function isLockWaitTimeout(PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === self::LOCK_WAIT_TIMEOUT;
    }
}
