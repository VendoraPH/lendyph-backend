<?php

namespace Tests\Feature\RateLimiting;

use App\Models\AuditLog;
use App\Models\MenuVisibilityOverride;
use App\Models\User;
use App\Support\RateLimiterStore;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use ReflectionProperty;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;

/**
 * Two requests in the same instant deadlocked on the database cache the rate
 * limiter counts in (mcc.lendyph.com, 2026-11-27 and 2026-12-01), and the
 * victim answered 500. The limiter now retries each of its cache operations
 * after a deadlock (RateLimiterStore), counting every hit exactly once, and
 * answers 409 when it can't, never 500.
 *
 * The limiter here counts in the real database cache table, through
 * DeadlockingDatabaseStore, which throws MySQL's errors on chosen calls.
 */
class RateLimiterDeadlockTest extends TestCase
{
    use MenuVisibilityTestHelpers;

    /**
     * The retry is refused inside a transaction (a deadlock rolls the whole
     * transaction back), so these tests run outside the usual wrapping one, as
     * production requests do.
     */
    protected bool $wrapsEachTestInTransaction = false;

    private const PROBE_LIMIT = 3;

    private int $probeRuns = 0;

    /**
     * The limiter is resolved while the application boots, so its cache is
     * pointed at the deadlocking store before that, as `cache.limiter` would
     * point it at any named store.
     */
    public function createApplication(): Application
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';

        $this->traitsUsedByTest = class_uses_recursive(static::class);

        $app->booting(function (Application $app): void {
            $app['config']->set('cache.stores.deadlocking', ['driver' => 'deadlocking', 'table' => 'cache']);
            $app['config']->set('cache.limiter', 'deadlocking');

            $cache = $app['cache'];
            $cache->extend('deadlocking', fn (Application $app, array $config) => $cache->repository(
                new DeadlockingDatabaseStore($app['db']->connection(), $config['table'], (string) $app['config']->get('cache.prefix')),
                $config,
            ));
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // A parallel run moves each process to its own database after the
        // application boots, purging the connection (and the cache stores) the
        // limiter's store was built with. Its store counts on the current
        // connection, so its transaction level is the one a test opens.
        $limiter = $this->app->make(CacheRateLimiter::class);
        $limiterStore = (new ReflectionProperty(CacheRateLimiter::class, 'cache'))->getValue($limiter)->getStore();
        $store = (new ReflectionProperty(RateLimiterStore::class, 'store'))->getValue($limiterStore);
        $store->setConnection(DB::connection());
        $store->setLockConnection(DB::connection());

        DeadlockingDatabaseStore::reset();

        RateLimiter::for('deadlock-probe', fn () => Limit::perMinute(self::PROBE_LIMIT)->by('probe'));
        Route::get('/deadlock-probe', function () {
            $this->probeRuns++;

            return response()->json(['ok' => true]);
        })->middleware('throttle:deadlock-probe');
    }

    protected function tearDown(): void
    {
        DeadlockingDatabaseStore::reset();

        parent::tearDown();
    }

    private function probeHits(): int
    {
        return (int) RateLimiter::attempts(md5('deadlock-probe'.'probe'));
    }

    public function test_a_deadlock_on_the_limiters_counter_does_not_fail_a_signed_in_request(): void
    {
        $token = User::where('username', 'super_admin')->firstOrFail()->createToken('auth-token')->plainTextToken;
        DeadlockingDatabaseStore::failNext('add', DeadlockingDatabaseStore::DEADLOCK);

        $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $this->assertGreaterThan(1, DeadlockingDatabaseStore::$calls['add'], 'the deadlocked add was tried again');
    }

    public function test_a_deadlock_then_success_counts_the_hit_exactly_once(): void
    {
        DeadlockingDatabaseStore::deadlockEachCallOnce('add', 'increment');

        $this->getJson('/deadlock-probe')->assertOk();

        $this->assertSame(1, $this->probeHits());
        $this->assertSame(1, $this->probeRuns);
        $this->assertSame(2, DeadlockingDatabaseStore::$calls['increment'], 'one deadlocked try and one counted try');
    }

    public function test_every_try_is_counted_so_the_limit_still_trips(): void
    {
        DeadlockingDatabaseStore::deadlockEachCallOnce('add', 'increment', 'put');

        for ($i = 1; $i <= self::PROBE_LIMIT; $i++) {
            $this->getJson('/deadlock-probe')->assertOk();
        }

        $this->getJson('/deadlock-probe')->assertTooManyRequests();
        $this->assertSame(self::PROBE_LIMIT, $this->probeHits());
        $this->assertSame(self::PROBE_LIMIT, $this->probeRuns);
    }

    public function test_sign_in_throttling_counts_every_try_through_deadlocks(): void
    {
        DeadlockingDatabaseStore::deadlockEachCallOnce('add', 'increment', 'put');

        // The `auth` limiter allows 10 tries per credential in 5 minutes.
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/auth/login', ['login' => 'super_admin', 'password' => 'wrong'])->assertUnauthorized();
        }

        $this->postJson('/api/auth/login', ['login' => 'super_admin', 'password' => 'password'])->assertTooManyRequests();
    }

    public function test_a_counter_that_deadlocks_on_every_try_answers_409(): void
    {
        Log::spy();
        DeadlockingDatabaseStore::failNext('increment', ...array_fill(0, RateLimiterStore::MAX_TRIES, DeadlockingDatabaseStore::DEADLOCK));

        $this->getJson('/deadlock-probe')
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Too many requests at once; please try again.']);

        $this->assertSame(0, $this->probeRuns, 'the request is not served uncounted');
        $this->assertSame(RateLimiterStore::MAX_TRIES, DeadlockingDatabaseStore::$calls['increment']);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Rate limiter cache contention: answered 409.'
            && $context['operation'] === 'increment'
            && $context['tries'] === RateLimiterStore::MAX_TRIES
            && $context['driver_code'] === DeadlockingDatabaseStore::DEADLOCK);
    }

    public function test_a_lock_wait_timeout_answers_409_without_waiting_again(): void
    {
        DeadlockingDatabaseStore::failNext('increment', DeadlockingDatabaseStore::LOCK_WAIT_TIMEOUT);

        $this->getJson('/deadlock-probe')
            ->assertStatus(409)
            ->assertJsonPath('message', RateLimiterStore::BUSY_MESSAGE);

        $this->assertSame(1, DeadlockingDatabaseStore::$calls['increment']);
        $this->assertSame(0, $this->probeRuns);
    }

    public function test_other_database_errors_are_not_retried_or_hidden(): void
    {
        DeadlockingDatabaseStore::failNext('increment', DeadlockingDatabaseStore::MISSING_TABLE);

        $this->withoutExceptionHandling();

        try {
            $this->getJson('/deadlock-probe');
            $this->fail('The missing-table error was not rethrown.');
        } catch (QueryException $e) {
            $this->assertSame(DeadlockingDatabaseStore::MISSING_TABLE, $e->errorInfo[1]);
        }

        $this->assertSame(1, DeadlockingDatabaseStore::$calls['increment']);
        $this->assertSame(0, $this->probeRuns);
    }

    public function test_inside_a_transaction_a_deadlock_answers_409_at_once(): void
    {
        DeadlockingDatabaseStore::failNext('increment', DeadlockingDatabaseStore::DEADLOCK);

        try {
            DB::transaction(fn () => RateLimiter::hit('in-a-transaction'));
            $this->fail('The deadlock was retried inside a transaction.');
        } catch (HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
        }

        $this->assertSame(1, DeadlockingDatabaseStore::$calls['increment']);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_inside_a_transaction_a_lock_wait_timeout_answers_409(): void
    {
        DeadlockingDatabaseStore::failNext('increment', DeadlockingDatabaseStore::LOCK_WAIT_TIMEOUT);

        try {
            DB::transaction(fn () => RateLimiter::hit('in-a-transaction'));
            $this->fail('The lock wait timeout inside a transaction was not answered 409.');
        } catch (HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
        }

        $this->assertSame(1, DeadlockingDatabaseStore::$calls['increment']);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_the_menu_visibility_override_is_never_checked_uncounted(): void
    {
        config(['cache.default' => 'database']);
        $this->setUpOverrideHash();
        $token = $this->tokenFor($this->superAdmin());
        DeadlockingDatabaseStore::failNext('increment', ...array_fill(0, RateLimiterStore::MAX_TRIES, DeadlockingDatabaseStore::DEADLOCK));

        $this->openOverride($token)
            ->assertStatus(409)
            ->assertJsonPath('message', RateLimiterStore::BUSY_MESSAGE);

        $this->assertFalse(MenuVisibilityOverride::query()->exists());
        $this->assertFalse(AuditLog::query()->where('action', 'like', 'menu_visibility_override_%')->exists(), 'the password was never checked');
    }

    public function test_the_menu_visibility_lockout_still_trips_through_limiter_deadlocks(): void
    {
        config(['cache.default' => 'database']);
        $this->setUpOverrideHash();
        $token = $this->tokenFor($this->superAdmin());
        DeadlockingDatabaseStore::deadlockEachCallOnce('add', 'increment', 'put');

        foreach (range(1, 5) as $try) {
            $this->asToken($token, 'POST', '/api/menu-visibility/override', ['password' => "wrong {$try}"])->assertStatus(422);
        }

        $this->openOverride($token)
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many tries. Try again in 15 minutes.');

        $this->assertFalse(MenuVisibilityOverride::query()->exists());
    }

    /**
     * The lockout counts in the default cache, not through the limiter, so a
     * deadlock there isn't retried; it still never lets a try reach the
     * password check uncounted.
     */
    public function test_a_deadlock_in_the_lockouts_own_count_never_checks_the_password(): void
    {
        config(['cache.default' => 'deadlocking']);
        $this->setUpOverrideHash();
        $token = $this->tokenFor($this->superAdmin());
        DeadlockingDatabaseStore::failNext('put', DeadlockingDatabaseStore::DEADLOCK);

        $this->withoutExceptionHandling();

        try {
            $this->openOverride($token);
            $this->fail('A try the lockout could not count went on to the password check.');
        } catch (QueryException $e) {
            $this->assertSame(DeadlockingDatabaseStore::DEADLOCK, $e->errorInfo[1]);
        }

        $this->assertFalse(MenuVisibilityOverride::query()->exists());
        $this->assertFalse(AuditLog::query()->where('action', 'like', 'menu_visibility_override_%')->exists(), 'the password was never checked');
    }

    public function test_only_the_limiters_own_database_cache_is_wrapped(): void
    {
        $shared = Cache::store('deadlocking');
        $limiterCache = RateLimiterStore::for($shared);

        $this->assertNotSame($shared, $limiterCache);
        $this->assertInstanceOf(RateLimiterStore::class, $limiterCache->getStore());
        $this->assertInstanceOf(DeadlockingDatabaseStore::class, $shared->getStore(), 'the shared repository keeps its own store');

        $array = Cache::store('array');
        $this->assertSame($array, RateLimiterStore::for($array));
    }
}
