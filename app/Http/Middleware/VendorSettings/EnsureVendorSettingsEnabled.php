<?php

namespace App\Http\Middleware\VendorSettings;

use App\Services\VendorSettings\VendorSettingsSite;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The code switch (`VENDOR_SETTINGS_ENABLED`, off by default) in front of
 * Settings → Vendora Link → Settings Link: while it is off every
 * `/settings/vendor-settings` route answers the same 404 as an address that
 * doesn't exist.
 */
class EnsureVendorSettingsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! VendorSettingsSite::codeSwitchOn()) {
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
