<?php

namespace App\Http\Middleware\VendorSettings;

use App\Services\VendorSettings\VendorSettingsSite;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The settings channel's two switches (contract §2): the code switch
 * (`VENDOR_SETTINGS_ENABLED`) and the site's own. While either is off every
 * `/vendor-settings/v1` route answers the same 404 as an address that doesn't
 * exist. First on the channel's stack, ahead of its limiter
 * (bootstrap/app.php), so it is never a 429 instead.
 */
class EnsureVendorSettingsLinkOn
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! VendorSettingsSite::linkOn()) {
            throw EnsureVendorSettingsEnabled::notFound($request);
        }

        return $next($request);
    }
}
