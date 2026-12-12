<?php

namespace App\Http\Middleware\VendorSettings;

use App\Services\VendorSettings\VendorCrmSignature;
use App\Services\VendorSettings\VendorSettingsAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The settings channel's signature (Vendora Settings Link, contract §8).
 *
 * - Every failure answers the one 401 "The request isn't signed by Vendora
 *   CRM.", whatever failed. A refused request that carried signing headers is
 *   audited with the reason in words (actor type `vendor`).
 * - With no shared cache to remember nonces, nothing is accepted: 503 in words.
 * - A signed request runs, then one audit row (actor type `vendor`) records it
 *   and its status; a HEAD isn't recorded.
 *
 * The limiter has already verified it (VendorSettingsServiceProvider); its
 * answer is reused, so a nonce is spent once.
 */
class EnsureVendorSettingsSigned
{
    public const REFUSAL = "The request isn't signed by Vendora CRM.";

    public const NO_SHARED_CACHE = "This site can't take Vendora CRM's settings yet: it needs a shared cache to remember signed requests. Ask Vendora to set one up.";

    /** The request attribute that carries the accepted key id. */
    public const KEY_ID = 'vendor_settings_key_id';

    public function handle(Request $request, Closure $next): Response
    {
        $verdict = VendorCrmSignature::verify($request);

        if ($verdict['result'] === VendorCrmSignature::NO_SHARED_CACHE) {
            return response()->json(['message' => self::NO_SHARED_CACHE], 503);
        }

        if ($verdict['result'] !== VendorCrmSignature::OK) {
            if (VendorCrmSignature::looksSigned($request)) {
                VendorSettingsAudit::refused($request, $verdict['result'], $verdict['key_id']);
            }

            return response()->json(['message' => self::REFUSAL], 401);
        }

        $request->attributes->set(self::KEY_ID, $verdict['key_id']);

        $response = $next($request);

        if (! $request->isMethod('HEAD')) {
            VendorSettingsAudit::request($request, (string) $verdict['key_id'], $response->getStatusCode());
        }

        return $response;
    }
}
