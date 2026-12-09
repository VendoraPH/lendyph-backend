<?php

namespace Tests\Feature\RateLimiting;

use App\Models\PortalLoginEvent;
use App\Models\PortalUser;
use App\Support\DatabaseRateLimiter;
use App\Support\RateLimiterStore;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use ReflectionProperty;
use Tests\Feature\Portal\PortalTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The throttle counts each try first and then checks the count it got back
 * (security review, 2026-12-09). The framework checked first, so tries sent
 * at the same moment all read the count from before any of them landed, and a
 * burst got as many password checks as the server handled at once.
 *
 * A burst is simulated deterministically: the burst limiter answers every
 * check with the count from before the burst (nothing counted yet), as each
 * try sees it when all arrive together, and records the count each try's own
 * increment got back.
 */
class CountFirstThrottleTest extends TestCase
{
    use PortalTestHelpers, SetupLendyPH;

    /**
     * A limiter on the same cache as the application's, with its named
     * limiters, whose every check sees nothing counted yet.
     *
     * @return CacheRateLimiter&object{counts: array<string, list<int>>, checks: int}
     */
    private function burstLimiter(): CacheRateLimiter
    {
        $real = $this->app->make(CacheRateLimiter::class);
        $cache = (new ReflectionProperty(CacheRateLimiter::class, 'cache'))->getValue($real);

        $burst = new class($cache) extends CacheRateLimiter
        {
            /** @var array<string, list<int>> */
            public array $counts = [];

            public int $checks = 0;

            public function tooManyAttempts($key, $maxAttempts)
            {
                $this->checks++;

                return false;
            }

            public function increment($key, $decaySeconds = 60, $amount = 1)
            {
                $hits = parent::increment($key, $decaySeconds, $amount);
                $this->counts[$key][] = $hits;

                return $hits;
            }
        };

        $this->useLimiter($real, $burst);

        return $burst;
    }

    private function useLimiter(CacheRateLimiter $from, CacheRateLimiter $limiter): void
    {
        $limiters = new ReflectionProperty(CacheRateLimiter::class, 'limiters');
        $limiters->setValue($limiter, $limiters->getValue($from));

        $this->app->instance(CacheRateLimiter::class, $limiter);
    }

    private function staffLogin(string $password = 'wrong'): TestResponse
    {
        return $this->postJson('/api/auth/login', ['login' => 'super_admin', 'password' => $password]);
    }

    public function test_a_staff_sign_in_burst_gets_no_more_password_checks_than_the_limit(): void
    {
        $limiter = $this->burstLimiter();

        $statuses = [];
        for ($i = 1; $i <= 15; $i++) {
            $statuses[] = $this->staffLogin()->status();
        }

        // 10 tries per credential in 5 minutes: the first 10 reach the password check.
        $this->assertSame([...array_fill(0, 10, 401), ...array_fill(0, 5, 429)], $statuses);
        $this->assertSame(0, $limiter->checks, 'No try is decided on a count read before its own hit.');

        $credential = md5('auth'.'auth:cred:'.hash('sha256', 'super_admin|127.0.0.1'));
        $this->assertSame(range(1, 15), $limiter->counts[$credential], 'Each try got a count of its own.');
    }

    public function test_a_portal_sign_in_burst_gets_no_more_password_checks_than_the_limit(): void
    {
        $this->enablePortal();
        $portalUser = $this->portalMember();
        $number = $this->memberNumber($portalUser);
        $limiter = $this->burstLimiter();

        $statuses = [];
        for ($i = 1; $i <= 15; $i++) {
            $statuses[] = $this->portalJson('POST', '/api/portal/auth/login', ['member_number' => $number, 'password' => 'Wrong-pass-'.$i])->status();
            PortalUser::query()->whereKey($portalUser->id)->update(['locked_until' => null, 'failed_attempts' => 0, 'hard_locked_at' => null, 'status' => PortalUser::STATUS_ACTIVE]);
        }

        // 10 tries per member number in 15 minutes reach the sign-in.
        $this->assertSame([...array_fill(0, 10, 401), ...array_fill(0, 5, 429)], $statuses);
        $this->assertSame(10, PortalLoginEvent::query()->where('portal_user_id', $portalUser->id)->count());
        $this->assertSame(0, $limiter->checks);
    }

    public function test_a_refused_try_counts_and_the_window_still_ends_on_time(): void
    {
        $this->freezeTime();

        for ($i = 1; $i <= 10; $i++) {
            $this->staffLogin()->assertUnauthorized()
                ->assertHeader('X-RateLimit-Limit', 10)
                ->assertHeader('X-RateLimit-Remaining', 10 - $i);
        }

        $this->staffLogin()->assertTooManyRequests()
            ->assertHeader('Retry-After', 300)
            ->assertHeader('X-RateLimit-Limit', 10)
            ->assertHeader('X-RateLimit-Remaining', 0)
            ->assertHeader('X-RateLimit-Reset', now()->addSeconds(300)->getTimestamp());

        $this->travel(120)->seconds();

        // Refused again, counted, and the window's end hasn't moved.
        $this->staffLogin('password')->assertTooManyRequests()->assertHeader('Retry-After', 180);

        $credential = md5('auth'.'auth:cred:'.hash('sha256', 'super_admin|127.0.0.1'));
        $address = md5('auth'.'auth:ip:127.0.0.1');
        $this->assertSame(12, $this->app->make(CacheRateLimiter::class)->attempts($credential));
        $this->assertSame(10, $this->app->make(CacheRateLimiter::class)->attempts($address), 'A try the credential limit refused is not counted on the address limit after it.');

        $this->travel(180)->seconds();

        $this->staffLogin('password')->assertOk()->assertHeader('X-RateLimit-Remaining', 9);
    }

    public function test_the_database_limiter_counts_refused_tries_without_moving_the_window(): void
    {
        $real = $this->app->make(CacheRateLimiter::class);
        $limiter = new DatabaseRateLimiter(RateLimiterStore::for(Cache::store('database')));
        $this->useLimiter($real, $limiter);

        $limiter->for('count-first-probe', fn () => Limit::perMinute(3)->by('probe'));
        $runs = 0;
        Route::get('/count-first-probe', function () use (&$runs) {
            $runs++;

            return response()->json(['ok' => true]);
        })->middleware('throttle:count-first-probe');

        $this->freezeTime();

        foreach ([2, 1, 0] as $remaining) {
            $this->getJson('/count-first-probe')->assertOk()->assertHeader('X-RateLimit-Remaining', $remaining);
        }

        $this->getJson('/count-first-probe')->assertTooManyRequests()->assertHeader('Retry-After', 60);
        $this->travel(30)->seconds();
        $this->getJson('/count-first-probe')->assertTooManyRequests()->assertHeader('Retry-After', 30);

        $this->assertSame(5, $limiter->attempts(md5('count-first-probe'.'probe')));
        $this->assertSame(3, $runs);

        $this->travel(30)->seconds();

        $this->getJson('/count-first-probe')->assertOk()->assertHeader('X-RateLimit-Limit', 3)->assertHeader('X-RateLimit-Remaining', 2);
        $this->assertSame(4, $runs);
    }

    /**
     * A limit with an `after` callback counts only once the response is known,
     * so it keeps the framework's order: checked first, counted after.
     */
    public function test_a_limit_counted_after_the_response_keeps_the_framework_order(): void
    {
        $limiter = $this->app->make(CacheRateLimiter::class);
        $limiter->for('after-probe', fn () => Limit::perMinute(2)->by('after')->after(fn () => true));
        Route::get('/after-probe', fn () => response()->json(['ok' => true]))->middleware('throttle:after-probe');

        $this->getJson('/after-probe')->assertOk()->assertHeader('X-RateLimit-Remaining', 1);
        $this->getJson('/after-probe')->assertOk()->assertHeader('X-RateLimit-Remaining', 0);
        $this->getJson('/after-probe')->assertTooManyRequests();

        $this->assertSame(2, $limiter->attempts(md5('after-probe'.'after')));
    }
}
