<?php

namespace App\Http\Middleware\VendorUsage;

use App\Services\VendorUsage\VendorUsageSite;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The usage feed's two switches (CRM sales wave S4, S4-L6, S4-L12): the code
 * switch (`VENDOR_USAGE_ENABLED`) and the site's own. While either is off
 * every `/vendor-usage/v1` route answers the same 404 as an address that
 * doesn't exist, so nothing shows the feed is there. First on the feed's
 * stack, ahead of its limiter (bootstrap/app.php), so it is never a 429
 * instead.
 */
class EnsureVendorUsageFeedEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! VendorUsageSite::feedOn()) {
            throw self::notFound($request);
        }

        return $next($request);
    }

    /** The router's own answer to an unknown address, word for word. */
    public static function notFound(Request $request): NotFoundHttpException
    {
        return new NotFoundHttpException(sprintf('The route %s could not be found.', $request->path()));
    }
}
