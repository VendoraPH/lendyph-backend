<?php

namespace Tests\Feature\RateLimiting;

use Exception;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\QueryException;
use PDOException;
use ReflectionProperty;

/**
 * The real database cache store, with MySQL's deadlock, lock wait timeout or
 * another error thrown on chosen calls to `get`, `add`, `increment`, `put`,
 * `forget` and `forgetExpired` (the delete a read makes of an expired row),
 * before the call reaches the table (so a failed call writes nothing, as InnoDB rolls a
 * deadlock victim back).
 *
 * An `increment` fails inside a transaction of its own, as the real one's
 * SELECT … FOR UPDATE does, so the error reaches the caller the way Laravel's
 * transaction handling passes it on: as it is with no transaction open, and as
 * a DeadlockException (code 0, the database's error as its previous) inside an
 * open one.
 */
final class DeadlockingDatabaseStore extends DatabaseStore
{
    public const DEADLOCK = 1213;

    public const LOCK_WAIT_TIMEOUT = 1205;

    public const MISSING_TABLE = 1146;

    /** @var array<string, list<int>> per operation, the driver codes its next calls fail with, in order */
    private static array $failures = [];

    /** @var array<string, true> operations whose every call deadlocks once before it goes through */
    private static array $deadlockEachCallOnce = [];

    /** @var array<string, int> per operation, how many times it was called */
    public static array $calls = [];

    /** How many of the next increments find their row gone and return false, as after another read deleted it expired. */
    public static int $incrementsFindingNoRow = 0;

    public static function reset(): void
    {
        self::$failures = [];
        self::$deadlockEachCallOnce = [];
        self::$calls = [];
        self::$incrementsFindingNoRow = 0;
    }

    /** The operation's next calls fail with these driver codes, one each. */
    public static function failNext(string $operation, int ...$driverCodes): void
    {
        self::$failures[$operation] = [...(self::$failures[$operation] ?? []), ...$driverCodes];
    }

    /** Every call of the operation deadlocks on its first try and goes through on its second. */
    public static function deadlockEachCallOnce(string ...$operations): void
    {
        foreach ($operations as $operation) {
            self::$deadlockEachCallOnce[$operation] = true;
        }
    }

    public function get($key)
    {
        $this->failIfPlanned('get');

        return parent::get($key);
    }

    public function forget($key)
    {
        $this->failIfPlanned('forget');

        return parent::forget($key);
    }

    protected function forgetManyIfExpired(array $keys, bool $prefixed = false)
    {
        $this->failIfPlanned('forgetExpired');

        return parent::forgetManyIfExpired($keys, $prefixed);
    }

    public function add($key, $value, $seconds)
    {
        $this->failIfPlanned('add');

        return parent::add($key, $value, $seconds);
    }

    public function increment($key, $value = 1)
    {
        $this->getConnection()->transaction(fn () => $this->failIfPlanned('increment'));

        if (self::$incrementsFindingNoRow > 0) {
            self::$incrementsFindingNoRow--;

            return false;
        }

        return parent::increment($key, $value);
    }

    public function put($key, $value, $seconds)
    {
        $this->failIfPlanned('put');

        return parent::put($key, $value, $seconds);
    }

    private function failIfPlanned(string $operation): void
    {
        $call = self::$calls[$operation] = (self::$calls[$operation] ?? 0) + 1;

        if (self::$failures[$operation] ?? []) {
            throw self::error(array_shift(self::$failures[$operation]));
        }

        if (isset(self::$deadlockEachCallOnce[$operation]) && $call % 2 === 1) {
            throw self::error(self::DEADLOCK);
        }
    }

    /** The QueryException MySQL's PDO driver raises for that driver code. */
    public static function error(int $driverCode): QueryException
    {
        [$sqlState, $text] = match ($driverCode) {
            self::DEADLOCK => ['40001', 'Deadlock found when trying to get lock; try restarting transaction'],
            self::LOCK_WAIT_TIMEOUT => ['HY000', 'Lock wait timeout exceeded; try restarting transaction'],
            default => ['42S02', "Table 'lendyph_testing.cache' doesn't exist"],
        };

        $pdo = new PDOException("SQLSTATE[{$sqlState}]: {$driverCode} {$text}");
        $pdo->errorInfo = [$sqlState, $driverCode, $text];
        (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, $sqlState);

        return new QueryException('mysql', 'insert ignore into `cache` (`expiration`, `key`, `value`) values (?, ?, ?)', [], $pdo);
    }
}
