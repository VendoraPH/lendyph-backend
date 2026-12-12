<?php

use App\Http\Middleware\AllowAuthOrSubmissionToken;
use App\Http\Middleware\BlockHiddenModules;
use App\Http\Middleware\CheckTokenExpiry;
use App\Http\Middleware\EnsureCicEnabled;
use App\Http\Middleware\EnsureExistingLoansEnabled;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\OptionalSanctumAuth;
use App\Http\Middleware\Portal\CheckPortalTokenExpiry;
use App\Http\Middleware\Portal\EnsurePortalFeature;
use App\Http\Middleware\Portal\EnsurePortalMemberActive;
use App\Http\Middleware\Portal\EnsurePortalToken;
use App\Http\Middleware\Portal\RequirePortalTerms;
use App\Http\Middleware\PublicApply\EnsureOriginationEnabled;
use App\Http\Middleware\PublicApply\PublicApplyNoStore;
use App\Http\Middleware\ReceiptShare\EnsureReceiptShareLinksEnabled;
use App\Http\Middleware\ReceiptShare\PublicReceiptHeaders;
use App\Http\Middleware\RejectInvalidUtf8;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustFrontendProxy;
use App\Http\Middleware\VendorSettings\EnsureVendorSettingsEnabled;
use App\Http\Middleware\VendorUsage\EnsureVendorUsageFeedEnabled;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The previous note here said trustProxies() was deliberately NOT called
        // because there is "no CDN or load balancer in front" of this API. That
        // premise was wrong, and it is what caused the production bug this call
        // fixes: a browser never talks to this API directly. The Next.js
        // frontend rewrites every JSON call server-side (next.config.ts), so
        // REMOTE_ADDR on /api/borrowers is the frontend server, identically for
        // every applicant on the planet. `throttle:public-registration` keys on
        // $request->ip(), so it collapsed into ONE global bucket per deployment
        // and the second person to register in any 10-minute window got a 429.
        //
        // The trusted list itself lives in config/trustedproxy.php (env
        // TRUSTED_PROXIES), which TrustProxies reads at request time — env() is
        // unreadable here, and config:cache means it is unreadable at runtime
        // full stop.
        //
        // That list ships EMPTY, so the paragraph above describes what this
        // call makes possible rather than what it currently does. Trusting an
        // address lets that address choose $request->ip() for its own
        // requests, and this host also runs unrelated third-party apps, so its
        // public IP is not a safe entry — nor is loopback. Turning it on needs
        // the frontend to authenticate itself as the proxy with a
        // server-side-only shared secret; that is TrustFrontendProxy below. The
        // limiter split in AppServiceProvider fixes the reported bug on its
        // own, without this. See config/trustedproxy.php.
        //
        // Only X-Forwarded-For is trusted, explicitly. The framework default
        // also trusts X-Forwarded-Host, and Next stamps x-forwarded-host on
        // every proxied request — honouring it would move $request->root() onto
        // the frontend host, so the signed links Borrower::photoUrl() mints
        // would point at a host with no /api/files/* route AND carry a
        // signature computed over the wrong URL.
        //
        // Spoofing does not work: the frontend vhost sets
        // `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for`, which
        // APPENDS the real peer. Symfony resolves rightmost-untrusted, so a
        // browser-supplied `X-Forwarded-For: 6.6.6.6` becomes
        // "6.6.6.6, <browser-ip>" and the real browser IP is still what wins.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR);

        // The frontend proves it is the proxy with a server-only shared secret
        // (config/trustedproxy.php `proxy_secret`). With the secret unset this
        // subclass is the framework's TrustProxies, unchanged.
        $middleware->replace(TrustProxies::class, TrustFrontendProxy::class);

        // Keep the optional-auth middleware AHEAD of ThrottleRequests.
        //
        // routes/api.php declares the public-registration stacks as
        // [OptionalSanctumAuth, throttle:..., ...] precisely so the limiter can
        // see $request->user() and hand operators Limit::none(). Declaring it
        // is not enough: Router::resolveMiddleware() runs the gathered stack
        // through SortedMiddleware, which reorders by the framework's priority
        // list. ThrottleRequests sits at priority 7 and SubstituteBindings at
        // 10, and the api group contributes SubstituteBindings ahead of the
        // route's own middleware — so the sorter hoists `throttle:...` above
        // SubstituteBindings and, in doing so, steps straight over
        // OptionalSanctumAuth, which is not in the priority list at all and is
        // therefore never considered.
        //
        // The observable effect was that BOTH registration limiters ran with a
        // null $request->user(): the `Limit::none()` operator exemption in
        // AppServiceProvider could never fire, so authenticated staff were
        // metered on the anonymous per-IP buckets. Naming these two here puts
        // them in the priority list immediately before ThrottleRequests, which
        // is what makes the declared order actually survive the sort.
        //
        // This does not disturb the auth:sanctum group: Authenticate already
        // outranks ThrottleRequests via the AuthenticatesRequests contract at
        // priority 6.
        $middleware->prependToPriorityList(ThrottleRequests::class, OptionalSanctumAuth::class);
        $middleware->prependToPriorityList(ThrottleRequests::class, AllowAuthOrSubmissionToken::class);

        // The public loan application's no-store and server switch run ahead
        // of its limiters too, so while LOAN_ORIGINATION_ENABLED is off every
        // request answers 404 (never 429) and every answer is no-store.
        $middleware->prependToPriorityList(ThrottleRequests::class, PublicApplyNoStore::class);
        $middleware->prependToPriorityList(ThrottleRequests::class, EnsureOriginationEnabled::class);

        // A shared receipt's headers and server switch too (finish run round 2,
        // decision 6): while RECEIPT_SHARE_LINKS_ENABLED is off every share link
        // route answers its 404 (never 429), and every public receipt answer,
        // a 429 included, is no-store.
        $middleware->prependToPriorityList(ThrottleRequests::class, PublicReceiptHeaders::class);
        $middleware->prependToPriorityList(ThrottleRequests::class, EnsureReceiptShareLinksEnabled::class);

        // The usage feed's switches too (CRM sales wave S4): while
        // VENDOR_USAGE_ENABLED or the site's own switch is off, every feed
        // route answers 404 (never 429), so nothing shows the feed is there.
        // Its token and allow-list checks stay behind the `vendor-usage`
        // limiter, which keys on the token they accept.
        $middleware->prependToPriorityList(ThrottleRequests::class, EnsureVendorUsageFeedEnabled::class);

        // The settings channel's switch too (Vendora Settings Link, contract
        // §8): while VENDOR_SETTINGS_ENABLED, the CRM's keys or the site host
        // are missing, every channel route answers 404 (never 429). Its
        // signature check stays behind the `vendor-settings` limiter, which
        // keys on the key id a valid signature proves.
        $middleware->prependToPriorityList(ThrottleRequests::class, EnsureVendorSettingsEnabled::class);

        // Keep the three post-auth gates AHEAD of SubstituteBindings.
        //
        // They were behind it, and that was a user-existence oracle. The cause
        // is not that binding is "hoisted above" them — it is not moved at all.
        // The `api` group SUPPLIES SubstituteBindings, and a group's middleware
        // is gathered outermost, ahead of anything the route itself declares;
        // the three gates are declared on the nested group in routes/api.php.
        // So binding starts in front on every one of these routes. What made
        // that position UNRECOVERABLE is their absence from this list: an
        // unlisted middleware keeps whatever index it was gathered at, and
        // listed middleware simply step over it. SortedMiddleware never had a
        // reason to consider them.
        //
        // The observable defect: for a caller whose token is live but flagged
        // `must_change_password`, binding answered 404 for an id that does not
        // exist while a live id got as far as RequirePasswordChange and came
        // back 423. RequirePasswordChange does not revoke the token, so the
        // probe is repeatable — walk the sequential ids and the 423s are the
        // real staff accounts. (EnsureUserIsActive and CheckTokenExpiry split
        // the same way, 403/404 and 401/404, but both delete the token, so
        // those are one shot each.)
        //
        // Position is deliberate. These go AFTER both throttle entries so the
        // six named limiters in AppServiceProvider keep seeing exactly the
        // $request->user() they see today — the two prepends above exist to
        // populate it, and nothing here may reorder that. Naming the gates
        // immediately before SubstituteBindings is the smallest move that
        // reaches in front of binding without crossing the meter.
        //
        // Order of these three calls is the order they end up in. Each call is
        // resolved against the CURRENT list and splices its middleware at the
        // index SubstituteBindings occupies at that moment, which pushes
        // binding one to the right — so the first call lands leftmost and the
        // last lands nearest to binding. Lines 86-87 read the same way:
        // OptionalSanctumAuth was named first and sorts first. The route-level
        // order (expiry, then active, then password) is preserved by declaring
        // them here in that same order, and routes/api.php explains why it
        // matters: a deactivated account must be turned away, not sent to a
        // change-password screen that would let it back in.
        //
        // Consequence worth knowing before something depends on it: a locked
        // user's request to a bound route is now refused BEFORE the model is
        // resolved. Nothing today reads a bound model from inside these three —
        // RequirePasswordChange keys on $request->route()?->getActionName(),
        // which comes off the route DEFINITION at match time, and its three
        // allowlisted actions take no URI parameter. But a future gate added
        // here that called $request->route('user') would get the raw string
        // from the URL, not a User, and would fail silently rather than loudly.
        //
        // Asserted on a real gathered stack in UserRouteEnumerationTest.
        $middleware->prependToPriorityList(SubstituteBindings::class, CheckTokenExpiry::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureUserIsActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, RequirePasswordChange::class);

        // The Member Portal's post-auth gates, for the same reason and in the
        // same place: ahead of SubstituteBindings, behind the throttles (portal
        // design §5). Portal routes bind nothing implicitly, so this guards
        // against one that ever does: a staff token, an idle token or a member
        // whose access ended is refused before any model is resolved, and the
        // portal limiter still sees the PortalUser `auth:portal` attached.
        // Asserted on the gathered stack in PortalRouteStackTest.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePortalToken::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, CheckPortalTokenExpiry::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsurePortalMemberActive::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, RequirePortalTerms::class);

        // A module hidden in Settings → Menu Visibility answers 404 on its own
        // API (finish run round 6). Listed last, so it sorts after every gate
        // above, staff and portal: an idle token is still expired and deleted
        // by CheckTokenExpiry (a 404 ahead of it would answer an idle token
        // and leave it alive; since finish run round 7 the idle checks, not
        // Sanctum, move last_used_at, after the limiters), and a deactivated or
        // locked sign-in still gets its own answer. Still ahead of
        // SubstituteBindings, so a hidden module's ids are never looked up.
        // The limiters run first: a hidden module's requests are metered like
        // any other's.
        $middleware->prependToPriorityList(SubstituteBindings::class, BlockHiddenModules::class);

        // CIC reporting's backend switch (CIC_ENABLED) answers 404 on every
        // /cic route while it is off, as a hidden module does: after the gates
        // and BlockHiddenModules, still ahead of SubstituteBindings, so no CIC
        // id is looked up while the module is off.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureCicEnabled::class);

        // The Existing Loans Registration wizard's switch
        // (EXISTING_LOANS_ENABLED) answers 404 the same way, ahead of
        // SubstituteBindings, so no registration id is looked up while it is off.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureExistingLoansEnabled::class);

        // An API guest is answered, never redirected. The framework default
        // sends every guest to route('login'), which this API-only app does
        // not have, so an unauthenticated api/* call without
        // `Accept: application/json` threw RouteNotFoundException and came
        // back 500. Returning null here lets the AuthenticationException
        // through to the renderer below, which answers the JSON 401. Web
        // routes keep the default redirect.
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*') ? null : route('login'),
        );

        // Invalid UTF-8 in any input answers 422, on every route, before a
        // controller, a /u pattern or MySQL can turn it into a 500.
        $middleware->append(RejectInvalidUtf8::class);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'portal.feature' => EnsurePortalFeature::class,
        ]);

        $middleware->api(prepend: [
            SecurityHeaders::class,
            ThrottleRequests::class.':api',
        ]);

        // BlockHiddenModules sits on the whole `api` group, so every route
        // file, staff, member portal and public, is covered without naming it
        // on each route (MenuModules decides which routes a hidden module
        // owns). Its place in the stack is the priority entry above.
        $middleware->api(append: [
            EnsureFrontendRequestsAreStateful::class,
            BlockHiddenModules::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every api/* route answers an unauthenticated caller with the same
        // JSON 401 an `Accept: application/json` request always got, whatever
        // Accept header it sent. Anything else falls through to the default
        // rendering, so web routes are unchanged.
        //
        // The message is fixed rather than read off the exception, so a future
        // throw with its own wording cannot tell a caller which way its token
        // failed.
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
        });
    })->create();
