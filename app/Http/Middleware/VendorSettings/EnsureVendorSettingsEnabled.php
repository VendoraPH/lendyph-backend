<?php

namespace App\Http\Middleware\VendorSettings;

use App\Services\VendorSettings\VendorSettingsSite;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The settings channel's switch (Vendora Settings Link, contract §8): while
 * `VENDOR_SETTINGS_ENABLED` is off, no CRM key is trusted or the site has no
 * host, every `/vendor-settings/v1` route answers the same 404 as an address
 * that doesn't exist, which the CRM reads as "not set up on this site yet".
 * First on the channel's stack, ahead of its limiter (bootstrap/app.php), so
 * it is never a 429 instead.
 */
class EnsureVendorSettingsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! VendorSettingsSite::channelOn()) {
            throw new NotFoundHttpException(sprintf('The route %s could not be found.', $request->path()));
        }

        return $next($request);
    }
}
