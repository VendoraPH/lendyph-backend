<?php

namespace App\Providers;

use App\Http\Middleware\EnsureLindaSeesAllBranches;
use App\Http\Middleware\ThrottleRequests;
use App\Models\CsvImportRun;
use App\Models\PortalUser;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BorrowerSubmissionTokenService;
use App\Services\CsvImport\CsvImportUploadService;
use App\Services\CsvImport\ImportErrorDigest;
use App\Services\Linda\LindaHttpError;
use App\Services\TokenIdleWindow;
use App\Services\TokenTimeout;
use App\Support\DatabaseRateLimiter;
use App\Support\RateLimiterPauseBudget;
use App\Support\RateLimiterStore;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests as FrameworkThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Signed file reads allowed per caller per minute.
     *
     * A borrower list renders one <img> per row, so a single page view bursts
     * up to ~100 GET /api/files/... in a second or two (production logged 613
     * from one address). Those requests carry no Authorization header — an
     * <img> cannot send one — so they key by IP and used to spend the shared
     * 60/min `api` budget, and admins got a 429 storm mid-render. 300 covers
     * three full list renders a minute; each request still has to present an
     * unexpired signature minted for an already-authorised caller.
     */
    private const FILE_READS_PER_MINUTE = 300;

    /**
     * Dashboard and report reads allowed per staff user per minute (finish
     * run round 7): GET under /api/dashboard/, /api/reports/ and
     * /api/accounting/dashboard.
     *
     * The Executive Dashboard asks for 17 things at once on its first load
     * (its 6 own endpoints, 9 reports, the accounting dashboard and a one-row
     * loan list), and a filter change asks again. On the shared 60/min, next
     * to the shell's own calls and the page just left, about 10 of them
     * answered 429 (round 6, BC12b). 16 of the 17 are reads counted here: 120
     * holds one load seven times over, and a development build's doubled load
     * (React runs each effect twice there) three times, while still capping
     * how fast one user can run heavy report queries. Its own `by()` prefix,
     * so it never shares a counter with the shared budget.
     */
    private const REPORT_READS_PER_MINUTE = 120;

    /**
     * Chunk uploads allowed per operator per minute.
     *
     * A CSV migration is one long request, cut up. The largest export this API
     * accepts is 100 MiB per file in 512 KiB chunks — two hundred PUTs for one
     * file, four hundred for a run — and the client sends several concurrently
     * while polling the run for progress. Against the shared 60/min `api`
     * budget an upload throttles itself to a crawl within the first ten
     * seconds and every other screen the same admin has open starts returning
     * 429 alongside it.
     *
     * 300/min lets a run's chunks flow at roughly the rate a good connection
     * can push them while still bounding bytes-to-disk: 300 x 512 KiB is about
     * 150 MB a minute from one operator, and only an operator — every import
     * route requires `imports:process`, which only super_admin and admin hold.
     */
    private const IMPORT_CHUNKS_PER_MINUTE = 300;

    /**
     * Everything else under /imports: opening a run, assembling, and the
     * status polling a client does while it uploads.
     *
     * Kept separate from the chunk tier so a client polling every second
     * cannot eat the budget its own upload needs, and so a runaway poll is
     * visible as a poll rather than as a stalled upload.
     */
    private const IMPORT_CONTROL_CALLS_PER_MINUTE = 120;

    /**
     * The `api` limiter's ceiling for import routes.
     *
     * Deliberately above IMPORT_CHUNKS_PER_MINUTE + IMPORT_CONTROL_CALLS_PER_MINUTE
     * so the two tiers above are what actually bind, and this is only the
     * backstop that keeps an import route somebody forgets to attach
     * `throttle:imports` to from running against no ceiling at all.
     */
    private const IMPORT_REQUESTS_PER_MINUTE = 480;

    /**
     * What a caller WITHOUT `imports:process` gets on an import route.
     *
     * The elevated tiers above are sized for a legitimate migration and are
     * eight times the app-wide ceiling. Handing them out on the strength of the
     * route name alone would give every authenticated user — viewer, collector,
     * cashier — 300 requests a minute whose bodies nginx buffers and PHP writes
     * to disk before the controller's 403 is ever reached. The permission check
     * is what makes the elevated tier a privilege rather than a property of the
     * URL.
     */
    private const IMPORT_DENIED_PER_MINUTE = 10;

    /**
     * What a caller with NO user-management permission gets on `users.*`.
     *
     * The five `{user}` routes now answer such a caller with the same 404 a
     * missing id produces (App\Http\Requests\Concerns\MasksUserExistence), so
     * an individual probe learns nothing. The SWEEP was left untouched: these
     * routes name no limiter of their own, so a walk of sequential ids ran at
     * the flat `api` ceiling on the last line of that closure — 60 a minute,
     * 3,600 an hour, from any valid token on the deployment. A coop's staff
     * list is a few dozen accounts; an hour at that rate covers every id it
     * will ever issue, many times over.
     *
     * 10/min is IMPORT_DENIED_PER_MINUTE's number, reused rather than a second
     * one invented beside it: both answer the same question — what a caller who
     * cannot use an endpoint at all may spend finding that out. It costs
     * legitimate traffic nothing, because a caller holding none of
     * USER_MANAGEMENT_PERMISSIONS is refused by every route in the family
     * anyway; all it changes is how long the refusals take to collect.
     *
     * Its own `by()` prefix, so being cut off here leaves the same caller the
     * full 60/min they need for the screens they CAN use — and so a sweep
     * cannot be hidden inside ordinary traffic on a shared counter.
     */
    private const USER_ROUTES_DENIED_PER_MINUTE = 10;

    /**
     * The permissions that make a `users.*` route somebody's job.
     *
     * There is no single `imports:process` to test the way the import branch
     * does: the seven routes gate on five different permissions — index/show
     * `users:view`, store `users:create`, update `users:update`,
     * deactivate/reactivate `users:delete`, reset-password
     * `users:reset_password`.
     *
     * So the limiter asks "does this caller hold ANY of them", NOT "does this
     * caller hold the one THIS route needs". That is a deliberate choice rather
     * than an approximation of the per-route check:
     *
     *  - Holding none of them means being refused by every route in the family,
     *    so the low ceiling cannot bite anyone with work to do here. Picking a
     *    single permission instead — `users:view`, the obvious candidate —
     *    would throttle a role built with `users:reset_password` alone down to
     *    10/min on the one endpoint it exists to use. Roles are editable from
     *    the UI, so that is a real shape, not a hypothetical one.
     *  - A per-route mapping would restate the authorisation rules that live in
     *    App\Http\Requests\User\*, in a second place that cannot fail loudly
     *    when the two diverge. It would also buy nothing against the sweep this
     *    exists for: a caller who can enumerate through GET /users/{user}
     *    already holds `users:view`, and can just call GET /users instead.
     *
     * Consequence worth stating plainly: this does NOT mean "the caller is
     * authorised for the route they called". Someone holding only
     * `users:view` keeps the ordinary 60/min on reset-password too, where they
     * will be refused. That is accepted — they are refused with a 404 that
     * tells them nothing they could not already read from GET /users.
     *
     * @var list<string>
     */
    private const USER_MANAGEMENT_PERMISSIONS = [
        'users:view',
        'users:create',
        'users:update',
        'users:delete',
        'users:reset_password',
    ];

    public function register(): void
    {
        // The rate limiter counts through RateLimiterStore when its cache is the
        // database, so a deadlock between two requests on the `cache` table is
        // retried, counting every hit once, instead of answering 500, and
        // DatabaseRateLimiter never serves a hit it couldn't count. Built as
        // CacheServiceProvider builds it, from `cache.limiter`; an extender, so
        // it applies whenever that deferred provider binds the limiter. On any
        // other store the framework's limiter is kept as it is.
        $this->app->extend(CacheRateLimiter::class, function (CacheRateLimiter $limiter, Application $app): CacheRateLimiter {
            $cache = RateLimiterStore::for($app->make('cache')->driver($app['config']->get('cache.limiter')));

            return $cache->getStore() instanceof RateLimiterStore ? new DatabaseRateLimiter($cache) : $limiter;
        });

        // One pause budget per request (or queue job) for those retries.
        $this->app->scoped(RateLimiterPauseBudget::class);

        // The throttle leaves X-RateLimit-Remaining out, instead of answering
        // 409, when its read after the controller is contended. Bound under the
        // framework's name, so routes, the middleware priority list and
        // withoutMiddleware() are unchanged.
        $this->app->bind(FrameworkThrottleRequests::class, ThrottleRequests::class);
    }

    public function boot(): void
    {
        // Refuse to start with a token lifetime of 0 or below. See TokenTimeout.
        TokenTimeout::minutes();

        // Super-admin bypass — developer-side super_admin role gets all
        // permissions automatically. Client-side "admin" no longer bypasses
        // here; instead, the RoleAndPermissionSeeder gives the admin role
        // every permission directly, so this hook only matters as a safety
        // net for the platform team.
        //
        // Staff only: a member's PortalUser has no roles, and asking it
        // hasRole() would answer 500 to a Gate check rather than "no" (portal
        // design §0, finding 3). Anyone who isn't a staff User falls through
        // to the permission checks, which grant them nothing.
        Gate::before(function ($user) {
            return $user instanceof User && $user->hasRole('super_admin') ? true : null;
        });

        /**
         * The promotion upgrades from main in one run, so a migration's audit
         * row can land before audit_logs has its later columns. During a
         * migrate run the audit writer leaves out the ones the table lacks,
         * and reads them again after each migration, since one may add them.
         * Outside a run it writes every column. See AuditLogService.
         */
        Event::listen(MigrationsStarted::class, static function (): void {
            AuditLogService::migrationsStarted();
        });
        Event::listen(MigrationEnded::class, static function (): void {
            AuditLogService::forgetColumns();
        });
        Event::listen(MigrationsEnded::class, static function (): void {
            AuditLogService::migrationsEnded();
        });

        /**
         * Capture `last_used_at` while it still says what it said when the
         * request arrived.
         *
         * Sanctum's Guard fires this event while resolving the caller. Its own
         * overwrite of the column is turned off (`sanctum.last_used_at`, finish
         * run round 7): the idle checks move it after the limiters instead.
         * CheckTokenExpiry reads what is captured here. See
         * App\Services\TokenIdleWindow.
         */
        Event::listen(function (TokenAuthenticated $event): void {
            if ($event->token instanceof PersonalAccessToken) {
                TokenIdleWindow::capture(request(), $event->token);
            }
        });

        /**
         * The 429 body for the public-registration limiters.
         *
         * The framework's default is a bare "Too Many Attempts." The public
         * registration form is filled in by coop members, not developers, and
         * the frontend strips that exact phrase as framework boilerplate — so
         * a throttled applicant saw a blank error and simply retried, spending
         * the little quota they had left. This copy must never contain that
         * phrase. `retry_after` is seconds, so the form can count down instead
         * of guessing.
         *
         * Signature is fixed by ThrottleRequests::buildException().
         *
         * @param  array<string, int>  $headers
         */
        $tooMany = function (Request $request, array $headers): JsonResponse {
            return response()->json([
                'message' => "You've made several submissions in a short time. Please wait a few minutes and try again.",
                'retry_after' => (int) ($headers['Retry-After'] ?? 0),
            ], 429, $headers);
        };

        /**
         * Retention for CSV migration uploads.
         *
         * The moment a run is DECIDED — completed, or cancelled by an operator
         * — the files it uploaded stop being useful and start being a
         * liability: an assembled customers CSV is every member's name,
         * birthdate, contact number and income in plaintext, and once those
         * rows are staged into `csv_import_rows` the file has done its job.
         * Hung off the model rather than written into each transition so that
         * whoever moves a run to a terminal phase — the importer, a future
         * admin action, anything — cannot forget to clean up. Cancellation
         * calls the same method directly, so it never depends on this listener
         * being wired.
         *
         * DELIBERATELY NARROWER THAN `CLOSED_PHASES`. This keyed off that list,
         * which includes `failed`, and the processor writes a run off as
         * `failed` on ANY Throwable — so a single deadlock or lock-wait timeout
         * deleted both assembled source files the instant it was caught,
         * leaving a half-imported book with nothing to re-run from. Verified
         * from a console process, not theorised: the file existed before the
         * save and was gone after it. `failed` runs now keep their files and
         * are collected by the reconciling sweep once
         * `imports.failed_run_retention_hours` has passed. The staged rows are
         * untouched either way, so nothing is lost by waiting.
         *
         * See CsvImportUploadService::STORAGE_RELEASE_PHASES — the list is
         * published there rather than written out here, so this listener cannot
         * drift from the sweep that backs it up.
         *
         * `wasChanged('phase')` so this fires on the transition rather than on
         * every subsequent save of an already-finished run.
         *
         * The one gap worth knowing: Eloquent model events do not fire for mass
         * updates. `CsvImportRun::query()->update(['phase' => 'completed'])`
         * will NOT trigger this; `$run->update(...)` or `save()` will. It is
         * covered from the other side by
         * CsvImportUploadService::releaseAbandonedStorage(), a reconciling
         * sweep that walks from the run row to what is actually on disk. This
         * listener is the timely path; that sweep is the guaranteed one.
         *
         * (The importer's 14-day prune is NOT an example of that gap — it saves
         * per row, so this listener does fire for it. What matters about the
         * prune is the other thing: it saves inside a transaction, which is why
         * releaseStorage() defers its unlinks to `DB::afterCommit` rather than
         * unlinking where it is called.)
         *
         * Safe to reach here from a console or queue process as well as a web
         * request. The uid trap on this disk is about CREATING files a
         * root-owned 0700 directory then hides from php-fpm; deleting creates
         * nothing and root may unlink anything.
         *
         * `csv_import_rows` still holds the same personal data row by row and
         * needs its own retention decision, which is a policy call rather than
         * something this listener can make.
         *
         * HOUSEKEEPING MUST NOT BE ABLE TO FAIL THE IMPORT IT IS TIDYING UP
         * AFTER. A `saved` listener runs inside the save, so anything thrown
         * here propagates out of `$run->save()` and out of whatever was calling
         * it. The processor completes a run by saving it into `completed`
         * inside its own try/catch; an unlink that failed on a disk error, a
         * permissions change or an NFS blip would therefore turn a run that had
         * already written every member and every loan correctly into `failed`.
         * The data is committed and only the bookkeeping is wrong, which is the
         * worst available shape — the operator sees "failed" and may reasonably
         * re-run.
         *
         * So it is caught, logged at `error` with the run and the reason, and
         * the save proceeds. The trade is deliberate and only goes one way: a
         * file left on the volume is recoverable, and
         * releaseAbandonedStorage() is precisely the thing that will find it on
         * the next import or the next scheduled tick. A wrongly-failed run is
         * not recoverable without somebody editing a phase by hand.
         */
        CsvImportRun::saved(function (CsvImportRun $run): void {
            if (! $run->wasChanged('phase')) {
                return;
            }

            if (! in_array($run->phase, CsvImportUploadService::STORAGE_RELEASE_PHASES, true)) {
                return;
            }

            try {
                app(CsvImportUploadService::class)->releaseStorage($run);
            } catch (Throwable $e) {
                /*
                 * The digest, not the message. This listener fires on a phase
                 * write to a run whose staged rows are the cooperative's
                 * membership, and it logs to the DEFAULT channel — `single`:
                 * one file, never rotated, mode 644. A QueryException reaching
                 * here would carry the failing SQL with its bindings
                 * substituted. See ImportErrorDigest.
                 *
                 * This site is outside the reach of
                 * tests/Unit/CsvImportExceptionMessageArchTest.php on purpose —
                 * it is a shared provider, and an arch test that fails somebody
                 * for an unrelated line in another feature gets deleted. What
                 * holds it instead is
                 * CsvImportUploadApiTest::test_a_failing_storage_release_does_not_fail_the_run_it_was_tidying_up_after(),
                 * which pins the shape of this very context.
                 */
                Log::error('csv-import: could not release a finished run\'s storage', [
                    'csv_import_run_id' => $run->id,
                    'phase' => $run->phase,
                    'consequence' => 'The run\'s uploaded CSVs are still on the private disk. They hold member '
                        .'names, birthdates, contact numbers and incomes. releaseAbandonedStorage() will '
                        .'reconcile them on the next import or scheduled tick; if it keeps failing, that is a '
                        .'disk or permissions fault to fix rather than a run to re-import.',
                ] + ImportErrorDigest::context($e));

                ImportErrorDigest::recordDiagnostics($e, [
                    'csv_import_run_id' => $run->id,
                    'phase' => $run->phase,
                    'stage' => 'storage-release',
                ]);
            }
        });

        // API rate limiters
        RateLimiter::for('api', function (Request $request) {
            $caller = $request->user();

            // Member Portal routes carry their own limiters, keyed on the
            // member (portal design §5). Metering them here as well would put
            // every member who isn't signed in into one per-IP bucket, which is
            // the Next.js proxy's address for everyone (§0, finding 8).
            if ($request->routeIs('portal.*')) {
                return Limit::none();
            }

            // The public loan application (routes/api/public-apply/, every
            // route named `public-apply.*`) is anonymous for the same reason,
            // and LoanOriginationServiceProvider gives it its own limiters.
            // Both the name and the path must say so, so a route named
            // `public-apply.*` anywhere else is still metered here.
            if ($request->routeIs('public-apply.*') && $request->is('api/public-apply/*')) {
                return Limit::none();
            }

            // A shared receipt (`public-receipts.*`, api/public/receipts/) is
            // anonymous too, and ReceiptShareServiceProvider meters it with its
            // own limiter. The name and the path must both say so, as above.
            if ($request->routeIs('public-receipts.*') && $request->is('api/public/receipts/*')) {
                return Limit::none();
            }

            // The usage feed (`vendor-usage.*`, api/vendor-usage/) takes no
            // staff token, and VendorUsageServiceProvider meters it with its
            // own limiter, per usage token. The name and the path must both
            // say so, as above.
            if ($request->routeIs('vendor-usage.*') && $request->is('api/vendor-usage/*')) {
                return Limit::none();
            }

            // The settings channel (`vendor-settings.*`, api/vendor-settings/)
            // takes no staff token either, and VendorSettingsServiceProvider
            // meters it per signing CRM key. The name and the path must both
            // say so, as above.
            if ($request->routeIs('vendor-settings.*') && $request->is('api/vendor-settings/*')) {
                return Limit::none();
            }

            // A portal user's id is not a staff id: portal user 7 and staff user
            // 7 must not share one bucket (§0, finding 4).
            $key = $caller instanceof PortalUser ? 'portal:'.$caller->getKey() : ($caller?->getKey() ?: $request->ip());

            // Signed file reads get their own bucket rather than a raised
            // global ceiling: a photo-heavy list render must not be able to
            // exhaust the quota that protects every other endpoint, and the
            // reverse — an export loop starving the images on screen — is
            // just as bad. Separate `by()` prefix, so the two never share a
            // counter. Deliberately NOT Limit::none(): these routes stream
            // bytes off disk and stay worth capping.
            if ($request->routeIs('files.*')) {
                return Limit::perMinute(self::FILE_READS_PER_MINUTE)->by('files:'.$key);
            }

            // CIC reads, staff only: their own bucket, apart from the rest of
            // the app, answering in CIC's words, so a CIC screen's 429 always
            // reads the same (the route-level `cic` limiter, at 30, is the
            // one a screen meets first).
            if ($caller instanceof User && $request->isMethod('GET') && $request->is('api/cic/*')) {
                return Limit::perMinute(CicServiceProvider::API_READS_PER_MINUTE)->by('cic-reads:'.$caller->getKey())
                    ->response(CicServiceProvider::tooMany(...));
            }

            // Dashboard and report reads, staff only (REPORT_READS_PER_MINUTE).
            // Writes on these paths, exports' own 5/min and every other route
            // keep their limits.
            if ($caller instanceof User && $request->isMethod('GET') && $request->is('api/dashboard/*', 'api/reports/*', 'api/accounting/dashboard')) {
                return Limit::perMinute(self::REPORT_READS_PER_MINUTE)->by('report-reads:'.$caller->getKey());
            }

            /**
             * Import routes are metered by the `imports` limiter below; this
             * branch exists because that limiter alone would be inert.
             *
             * `ThrottleRequests::class.':api'` is PREPENDED to the whole api
             * middleware group in bootstrap/app.php, so it applies to every
             * route in routes/api.php whether or not the route also names a
             * limiter of its own. A route-level `throttle:imports` therefore
             * stacks on top of this one rather than replacing it, and the
             * lower of the two is what a caller feels — 60/min, which is a
             * fifth of what one upload needs. Raising the ceiling has to
             * happen here, exactly as it does for `files.*` above.
             *
             * Its own `by()` prefix, so it cannot share a counter with either
             * tier of the `imports` limiter.
             */
            if ($request->routeIs('imports.*')) {
                if (! $request->user()?->can('imports:process')) {
                    return Limit::perMinute(self::IMPORT_DENIED_PER_MINUTE)->by('imports:api:denied:'.$key);
                }

                return Limit::perMinute(self::IMPORT_REQUESTS_PER_MINUTE)->by('imports:api:'.$key);
            }

            /**
             * User management, for a caller who holds none of the permissions
             * any of these routes require.
             *
             * The shape is the import branch's, the direction is the opposite:
             * this raises NOTHING. A permitted caller falls through to the
             * shared 60/min on the line below, deliberately, so that nobody's
             * total budget grows — a second 60/min bucket keyed `users:` would
             * hand every admin 120/min between the two. The only thing this
             * branch does is LOWER the ceiling for a caller who cannot use
             * these routes at all.
             *
             * `$request->user()` is readable here for the same reason it is in
             * the `imports` limiter: AuthenticatesRequests sits ahead of
             * ThrottleRequests in the framework's middleware priority list, so
             * the token is already resolved — while SubstituteBindings, the
             * FormRequest and the 404 that actually refuses the probe are all
             * still several layers away.
             *
             * WHAT THIS BRANCH CANNOT SEE, deliberately: a caller with no token
             * at all. The same ordering that makes `$request->user()` readable
             * puts Authenticate strictly in FRONT of this closure, so a
             * tokenless request 401s and never reaches any limiter. Resolved
             * stack for `users.deactivate` today, in order: SecurityHeaders,
             * EnsureFrontendRequestsAreStateful, `auth:sanctum`,
             * `throttle:api`, the three gates, SubstituteBindings — Authenticate
             * at index 2, ThrottleRequests at index 3, which follows from
             * AuthenticatesRequests preceding ThrottleRequests in the priority
             * list (indices 6 and 9 after bootstrap/app.php's prepends) and
             * Authenticate implementing that contract.
             *
             * Not worth closing, and the obvious fix is forbidden anyway.
             * Reordering is out: bootstrap/app.php explains that six named
             * limiters branch on `$request->user()` and all of them break if
             * the meter moves ahead of auth. And the value would be near zero
             * even if it were free — an anonymous probe gets the same 401 for
             * EVERY id, live or missing, so there is no answer to differentiate
             * and nothing for a bucket to deny. It would cap request volume,
             * which the shared 60/min and the login limiters already do, not
             * information. This branch exists for the case where information
             * IS on offer: a real token whose holder cannot use these routes.
             */
            if ($request->routeIs('users.*') && ! $request->user()?->canAny(self::USER_MANAGEMENT_PERMISSIONS)) {
                return Limit::perMinute(self::USER_ROUTES_DENIED_PER_MINUTE)->by('users:api:denied:'.$key);
            }

            return Limit::perMinute(60)->by($key);
        });

        /**
         * Login attempts, two tiers.
         *
         * This was a single Limit::perMinute(10)->by($request->ip()). Every
         * browser call reaches this API through the frontend's server-side
         * proxy, and TRUSTED_PROXIES ships empty, so that one bucket was — and
         * the address tier below still is — every login on the deployment.
         * Splitting the credential out is what makes the limit meaningful
         * without waiting on a trusted proxy.
         *
         * The tight tier keys on the credential being tried — `login` is the
         * field AuthController::login reads — combined with the address, which
         * is Laravel's own ThrottlesLogins shape. Keying on the username alone
         * would let anyone lock a named admin out of their own console at
         * will, and that trade is worse than the one it prevents. This tier is
         * the one actually stopping a brute force today.
         *
         * The address tier is a coop-wide backstop while every request shares
         * one address. 40 per 5 minutes is deliberately burstier than the 10
         * per minute it replaces: thirty staff signing in together at 8am used
         * to hit a wall in the first minute, and locking a whole coop out of
         * its only console is a worse failure than the sustained rate it
         * gives up (8/min against 10/min).
         *
         * The credential is hashed because rate-limiter keys are cache keys
         * and CACHE_STORE is `database` on every box: usernames and email
         * addresses do not belong in a table that nothing treats as sensitive.
         *
         * `login` is read RAW here — LoginRequest validates it inside the
         * controller, which is downstream of this closure — so it can be any
         * JSON type the caller likes. It must be narrowed to a string rather
         * than cast: `(string) []` raises an E_WARNING, HandleExceptions turns
         * that into a thrown ErrorException *inside this closure*, and the
         * throw happens before any hit() is recorded. The attempt would go
         * uncounted and write a full stack trace to an unrotated log on every
         * request. Narrowing keeps it a 422 from LoginRequest, and a counted
         * one.
         */
        RateLimiter::for('auth', function (Request $request) {
            $login = $request->input('login');
            $login = is_string($login) ? $login : '';

            $credential = hash('sha256', Str::lower(trim($login)).'|'.$request->ip());

            return [
                Limit::perMinutes(5, 10)->by('auth:cred:'.$credential),
                Limit::perMinutes(5, 40)->by('auth:ip:'.$request->ip()),
            ];
        });

        /**
         * CSV migration import — the chunked upload and everything around it.
         *
         * Keyed on the authenticated user id, never the address. Every route
         * under /imports sits inside the `auth:sanctum` group, and
         * `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests`
         * precedes `ThrottleRequests` in the framework's middleware priority
         * list, so the user is already resolved by the time this closure runs.
         * Keying on the address would be actively wrong here: TRUSTED_PROXIES
         * ships empty and every browser call arrives through the frontend's
         * server-side rewrite, so `$request->ip()` is one value for the whole
         * deployment and one admin's import would throttle another's.
         *
         * One Limit is returned, not two — the tier is chosen by route rather
         * than layered. Two tiers here would have to carry different `by()`
         * prefixes or silently collapse into a single counter that every
         * request decrements twice, the trap documented on
         * `public-registration` above; picking one avoids the question
         * entirely, and the two budgets are meant to be independent anyway.
         *
         * The IP fallback is unreachable while these routes stay behind
         * `auth:sanctum`, and exists so that a future unauthenticated import
         * route cannot key on null and hand every caller one shared bucket.
         */
        RateLimiter::for('imports', function (Request $request) {
            $user = $request->user();
            $key = $user?->id ?: $request->ip();

            /**
             * The elevated tiers are for people who can actually run an import.
             * ThrottleRequests sorts ahead of SubstituteBindings and long ahead
             * of the controller's authorize(), so without this check a caller
             * who will certainly be refused still gets the migration-sized
             * budget — and spends it writing chunk bodies to disk.
             */
            if (! $user?->can('imports:process')) {
                return Limit::perMinute(self::IMPORT_DENIED_PER_MINUTE)->by('imports:denied:'.$key);
            }

            if ($request->routeIs('imports.chunk')) {
                return Limit::perMinute(self::IMPORT_CHUNKS_PER_MINUTE)->by('imports:chunk:'.$key);
            }

            return Limit::perMinute(self::IMPORT_CONTROL_CALLS_PER_MINUTE)->by('imports:ctl:'.$key);
        });

        /*
         * Five calls a minute per user, on every export route and the import
         * product-mapping routes (routes/api.php). A refusal says so in
         * neutral words, with `retry_after` in seconds, instead of the bare
         * "Too Many Attempts." the screens strip as framework boilerplate.
         */
        RateLimiter::for('exports', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip())
                ->response(fn (Request $request, array $headers): JsonResponse => response()->json([
                    'message' => 'Too many requests. Wait a minute and try again.',
                    'retry_after' => (int) ($headers['Retry-After'] ?? 0),
                ], 429, $headers));
        });

        /**
         * POST /loans/amortization-calculator builds up to three schedules of
         * up to AmortizationCalculatorService::MAX_PERIODS rows per request,
         * so it gets a ceiling of its own beside the api group's.
         */
        RateLimiter::for('calculator', function (Request $request) {
            return Limit::perMinute(30)->by('calculator:'.($request->user()?->id ?: $request->ip()));
        });

        /**
         * POST /linda/chat, per user (Linda v1 plan, "Limits and cost"):
         * `linda.limits.per_minute` (10) a minute answers 429 `rate_limited`,
         * and `per_day` (100) in a fixed 24-hour window that starts at the
         * user's first question (Limit::perDay, not a calendar day) answers
         * 429 `daily_limit`. The api group's limiter still applies. Nothing is
         * counted while Linda is switched off (EnsureLindaEnabled answers 501
         * then), so turning it on starts everyone at zero, nor for a caller
         * EnsureLindaSeesAllBranches refuses: a refusal isn't a question. The
         * route sits behind auth:sanctum, so the caller is always a staff user
         * here.
         */
        RateLimiter::for('linda', function (Request $request) {
            $user = $request->user();

            if (! config('linda.enabled') || ! EnsureLindaSeesAllBranches::allows($user)) {
                return Limit::none();
            }

            return [
                Limit::perMinute((int) config('linda.limits.per_minute'))
                    ->by('linda:minute:'.$user->getKey())
                    ->response(fn (Request $request, array $headers) => LindaHttpError::rateLimited($headers)->toResponse()),
                Limit::perDay((int) config('linda.limits.per_day'))
                    ->by('linda:day:'.$user->getKey())
                    ->response(fn (Request $request, array $headers) => LindaHttpError::dailyLimit($headers)->toResponse()),
            ];
        });

        /**
         * Anonymous borrower creation — POST /borrowers, one request per
         * registration. The KYC uploads that follow it are metered separately
         * by `registration-uploads` below.
         *
         * This was 5 per 10 minutes covering the create AND both upload
         * endpoints, so a single applicant spent 3-5 of the 5 slots and the
         * next person to open the form was refused. Splitting the uploads out
         * is what makes a per-IP number meaningful here at all.
         *
         * Two tiers, and they MUST carry different `by()` prefixes:
         * ThrottleRequests keys each limit as md5($limiterName.$limit->key),
         * so two tiers sharing a key silently become one counter that every
         * request decrements twice.
         *
         * Burst absorbs a family or a branch office filling in forms together
         * on one NAT address; the hourly tier is what a scripted flood runs
         * into. Operators creating borrowers in bulk are exempt — they are
         * already authorised and would otherwise share quota with the public.
         */
        RateLimiter::for('public-registration', function (Request $request) use ($tooMany) {
            if ($request->user()) {
                return Limit::none();
            }

            $ip = $request->ip();

            return [
                Limit::perMinutes(10, 8)->by('reg:burst:'.$ip)->response($tooMany),
                Limit::perHour(30)->by('reg:hour:'.$ip)->response($tooMany),
            ];
        });

        /**
         * The two X-Submission-Token upload endpoints (photo + valid IDs).
         * Two tiers, and BOTH always apply.
         *
         * The token tier is the fair one. A token is issued per borrower row
         * and lives for BorrowerSubmissionTokenService::TTL_MINUTES, which
         * makes it exactly the budget we want to meter: one registration's
         * worth of uploads. It is also the one identifier here that no proxy
         * hop can collapse and no caller can forge — a submission token is
         * unguessable, and AllowAuthOrSubmissionToken has already bound it to
         * this borrower before the limiter runs. 24 is a photo plus several
         * valid IDs, each with a front and a back, plus room to retype a wrong
         * ID number or re-shoot a blurry photo. It is hashed for the same
         * reason the column is hashed: rate-limiter keys are cache keys, and a
         * live upload credential must not be readable from the cache table.
         *
         * The address tier is the one that bounds bytes-to-disk, and it is
         * unconditional because tokens are free: every POST /borrowers mints
         * another one. A per-token budget alone is not a budget at all — 30
         * tokens an hour (the `public-registration` ceiling) times 24 uploads
         * times a 20 MB valid-ID pair is ~14 GB an hour onto the private KYC
         * volume from one anonymous address, comfortably under the 60/min
         * `api` limiter. That was previously capped only by the shared-bucket
         * collapse this change removes, so the accident has to be replaced
         * with something deliberate. 120/hour lines up with the 30 creates an
         * hour the same address is already allowed (about four uploads each)
         * and puts a ~2.4 GB/hour ceiling on the worst case. Operators are
         * exempt entirely, so a branch office that needs more should be
         * signing in rather than using the public form.
         *
         * Distinct `by()` prefixes, so the two tiers cannot collapse onto one
         * counter. Token tier first: when a legitimate applicant runs out it
         * should be their own 15-minute retry-after they are told to wait, not
         * the hour-long one.
         *
         * The tokenless case keeps only the address tier. It is unreachable
         * today — AllowAuthOrSubmissionToken 401s anything with no token and
         * no bearer before this runs — but a null key would be a single global
         * bucket if the middleware order on those routes ever changed, and
         * that is the bug this whole change exists to fix.
         */
        RateLimiter::for('registration-uploads', function (Request $request) use ($tooMany) {
            if ($request->user()) {
                return Limit::none();
            }

            $limits = [];

            if ($token = $request->header('X-Submission-Token')) {
                $limits[] = Limit::perMinutes(BorrowerSubmissionTokenService::TTL_MINUTES, 24)
                    ->by('reg-upload:tok:'.hash('sha256', $token))
                    ->response($tooMany);
            }

            $limits[] = Limit::perHour(120)
                ->by('reg-upload:ip:'.$request->ip())
                ->response($tooMany);

            return $limits;
        });
    }
}
