<?php

namespace App\Http\Middleware\VendorSettings;

use App\Services\VendorSettings\VendorCrmSignature;
use App\Services\VendorSettings\VendorSettingsAudit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * The settings channel's signature (Vendora Settings Link, contract §8).
 *
 * - Every failure answers the one 401 "The request isn't signed by Vendora
 *   CRM.", whatever failed. A refusal that came after the CRM's signature
 *   verified (a stale time, a malformed or reused nonce) is audited with the
 *   reason in words (actor type `vendor`), once per key and nonce: a replay of
 *   it goes to the log like the rest. Any other refusal is unproven, so it
 *   goes to the application log only, at most one line per reason every 10
 *   minutes, and anyone on the internet can't fill the audit trail.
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

    /** How often an unproven refusal of each kind may reach the application log. */
    public const LOG_EVERY_SECONDS = 600;

    /** The request attribute that carries the accepted key id. */
    public const KEY_ID = 'vendor_settings_key_id';

    public function handle(Request $request, Closure $next): Response
    {
        $verdict = VendorCrmSignature::verify($request);

        if ($verdict['result'] === VendorCrmSignature::NO_SHARED_CACHE) {
            return response()->json(['message' => self::NO_SHARED_CACHE], 503);
        }

        if ($verdict['result'] !== VendorCrmSignature::OK) {
            $nonce = (string) $request->headers->get(VendorCrmSignature::HEADER_NONCE, '');

            if (VendorCrmSignature::signedByCrm($verdict['result'])
                && Cache::add('vendor-settings:refused-audit:'.$verdict['key_id'].':'.hash('sha256', $nonce), true, VendorCrmSignature::NONCE_SECONDS)) {
                VendorSettingsAudit::refused($request, $verdict['result'], $verdict['key_id']);
            } elseif (Cache::add('vendor-settings:refused-log:'.$verdict['result'], true, self::LOG_EVERY_SECONDS)) {
                Log::warning('Vendora settings channel: a request was refused because '.(VendorCrmSignature::WORDS[$verdict['result']] ?? $verdict['result']).' (logged once per reason every 10 minutes).');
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
