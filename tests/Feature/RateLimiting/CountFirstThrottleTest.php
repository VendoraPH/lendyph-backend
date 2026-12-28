<?php

namespace Tests\Feature\RateLimiting;

use App\Models\Branch;
use App\Models\OriginationApplication;
use App\Models\PortalLoginEvent;
use App\Models\PortalUser;
use App\Models\Role;
use App\Models\User;
use App\Services\Portal\Auth\MemberNumber;
use App\Support\DatabaseRateLimiter;
use App\Support\PhilippineMobile;
use App\Support\RateLimiterStore;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use ReflectionProperty;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Phase6\LoanOrigination\PublicIntake\PublicApplyHelpers;
use Tests\Feature\Portal\PortalTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The throttle counts each try first and then checks the count it got back
 * (security review, 2026-12-09). The framework checked first, so tries sent
 * at the same moment all read the count from before any of them landed, and a
 * burst got as many password checks as the server handled at once.
 *
 * Every limit is read first: a try that finds one already full is refused
 * and counts nowhere (security review of #445), so a full address or
 * deployment-wide limit never spends the per-person limits ahead of it.
 *
 * A burst is simulated deterministically: the burst limiter answers every
 * read with nothing counted yet, as each try reads the limits when all arrive
 * together, and records the count each try's own increment got back.
 */
class CountFirstThrottleTest extends TestCase
{
    use PortalTestHelpers, PublicApplyHelpers, SetupLendyPH;

    /**
     * A limiter on the same cache as the application's, with its named
     * limiters, whose every read sees nothing counted yet.
     *
     * @return CacheRateLimiter&object{counts: array<string, list<int>>, reads: int}
     */
    private function burstLimiter(): CacheRateLimiter
    {
        $real = $this->app->make(CacheRateLimiter::class);
        $cache = (new ReflectionProperty(CacheRateLimiter::class, 'cache'))->getValue($real);

        $burst = new class($cache) extends CacheRateLimiter
        {
            /** @var array<string, list<int>> */
            public array $counts = [];

            public int $reads = 0;

            public function attempts($key)
            {
                $this->reads++;

                return 0;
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
        $this->assertGreaterThanOrEqual(15, $limiter->reads, 'Every try read the limits as empty, as in a burst.');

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
        $this->assertGreaterThanOrEqual(15, $limiter->reads);
    }

    public function test_a_try_refused_by_a_full_limit_counts_nowhere_and_the_window_ends_on_time(): void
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

        // Refused again, uncounted, and the window's end hasn't moved.
        $this->staffLogin('password')->assertTooManyRequests()->assertHeader('Retry-After', 180);

        $credential = md5('auth'.'auth:cred:'.hash('sha256', 'super_admin|127.0.0.1'));
        $address = md5('auth'.'auth:ip:127.0.0.1');
        $this->assertSame(10, $this->app->make(CacheRateLimiter::class)->attempts($credential));
        $this->assertSame(10, $this->app->make(CacheRateLimiter::class)->attempts($address));

        $this->travel(180)->seconds();

        $this->staffLogin('password')->assertOk()->assertHeader('X-RateLimit-Remaining', 9);
    }

    public function test_the_database_limiter_refuses_a_full_window_without_moving_it(): void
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

        $this->assertSame(3, $limiter->attempts(md5('count-first-probe'.'probe')));
        $this->assertSame(3, $runs);

        $this->travel(30)->seconds();

        $this->getJson('/count-first-probe')->assertOk()->assertHeader('X-RateLimit-Limit', 3)->assertHeader('X-RateLimit-Remaining', 2);
        $this->assertSame(4, $runs);
    }

    /**
     * The framework added the timer on every hit, so a timer that expired
     * while its counter lived on was opened again for a whole window, and
     * Retry-After read up to a day long on the daily limits. The timer is put
     * with a new counter, and a later hit only fills a missing one (its put
     * failed), never moving one that exists.
     */
    public function test_a_hit_into_an_open_window_keeps_its_timer_and_restores_a_missing_one(): void
    {
        $limiter = new DatabaseRateLimiter(RateLimiterStore::for(Cache::store('database')));
        $key = 'timer-probe';
        $this->freezeTime();

        $limiter->increment($key, 60);
        $this->assertSame(60, $limiter->availableIn($key));

        $this->travel(10)->seconds();
        $this->assertSame(2, $limiter->increment($key, 60));
        $this->assertSame(50, $limiter->availableIn($key), 'A hit into the open window keeps its end.');

        // A timer whose put failed (a 409 after its retries) is restored by the next hit.
        Cache::store('database')->forget($key.':timer');
        $this->assertSame(0, $limiter->availableIn($key));
        $this->assertSame(3, $limiter->increment($key, 60));
        $this->assertSame(60, $limiter->availableIn($key), 'The missing timer is restored.');

        $this->travel(10)->seconds();
        $this->assertSame(4, $limiter->increment($key, 60));
        $this->assertSame(50, $limiter->availableIn($key), 'The restored timer keeps its end.');

        $this->travel(61)->seconds();

        $this->assertSame(1, $limiter->increment($key, 60));
        $this->assertSame(60, $limiter->availableIn($key), 'A new counter opens its own timer.');
    }

    private function fill(string $key, int $hits, int $decaySeconds): void
    {
        $this->app->make(CacheRateLimiter::class)->increment($key, $decaySeconds, $hits);
    }

    private function hits(string $key): int
    {
        return (int) $this->app->make(CacheRateLimiter::class)->attempts($key);
    }

    public function test_a_full_address_leaves_the_mobiles_code_limits_untouched(): void
    {
        $link = $this->enableIntake();
        $address = md5('public-apply-codes'.'public-apply:codes:ip:127.0.0.1');
        $this->fill($address, 10, 3600);

        $this->requestCode($link)->assertTooManyRequests()->assertHeader('Retry-After', 3600);

        $mobile = OriginationApplication::mobileHash((string) PhilippineMobile::normalise($this->staffMobile));
        $this->assertSame(0, $this->hits(md5('public-apply-codes'.'public-apply:codes:minute:'.$mobile)));
        $this->assertSame(0, $this->hits(md5('public-apply-codes'.'public-apply:codes:hour:'.$mobile)));
        $this->assertSame(10, $this->hits($address));
    }

    public function test_a_full_deployment_wide_portal_limit_leaves_the_members_sign_in_limit_untouched(): void
    {
        $this->enablePortal();
        $portalUser = $this->portalMember();
        $number = $this->memberNumber($portalUser);
        $this->fill(md5('portal-login'.'portal:login:all'), 300, 60);

        $this->portalJson('POST', '/api/portal/auth/login', ['member_number' => $number, 'password' => 'Wrong-pass-1'])->assertTooManyRequests();

        $this->assertSame(0, $this->hits(md5('portal-login'.'portal:login:'.MemberNumber::limiterKey($number))));
        $this->assertSame(0, PortalLoginEvent::query()->where('portal_user_id', $portalUser->id)->count());
    }

    public function test_staff_behind_a_full_address_dont_use_up_their_own_sign_in_limit(): void
    {
        $this->freezeTime();
        $this->fill(md5('auth'.'auth:ip:127.0.0.1'), 40, 300);

        foreach (range(1, 12) as $ignored) {
            $this->staffLogin('password')->assertTooManyRequests()->assertHeader('Retry-After', 300);
        }

        $this->assertSame(0, $this->hits(md5('auth'.'auth:cred:'.hash('sha256', 'super_admin|127.0.0.1'))));

        $this->travel(301)->seconds();

        $this->staffLogin('password')->assertOk();
    }

    public function test_lindas_full_daily_limit_answers_with_its_own_refusal_and_spares_the_minute(): void
    {
        config()->set('linda.enabled', true);
        config()->set('linda.driver', 'none');

        $role = Role::create(['name' => 'linda_'.Str::lower(Str::random(10)), 'guard_name' => 'web']);
        $role->givePermissionTo(['linda:use', 'branches:view_all']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::factory()->inBranches(Branch::query()->orderBy('id')->firstOrFail())->create();
        $user->assignRole($role);

        $this->fill(md5('linda'.'linda:day:'.$user->getKey()), (int) config('linda.limits.per_day'), 86400);

        $this->actingAs($user)->postJson('/api/linda/chat', ['message' => 'Hi'])
            ->assertTooManyRequests()
            ->assertJsonPath('error_code', 'daily_limit');

        $this->assertSame(0, $this->hits(md5('linda'.'linda:minute:'.$user->getKey())));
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
