<?php

namespace App\Http\Middleware\VendorSettings;

use App\Models\User;
use App\Models\VendorSettingsLink;
use App\Models\VendorSettingsToken;
use App\Services\VendorSettings\VendorSettingsAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The settings channel's token and allow-list (contract §2).
 *
 * - The bearer value must be an active `vs_` token whose issuer is still an
 *   active user holding `vendor_settings:manage`: the token stands for that
 *   Super Admin, so it stops when their access does. Anything else, a `vu_`
 *   usage token or a staff or member Sanctum token included, answers the one
 *   401. A settings token isn't a Sanctum token, so it opens no other route.
 * - While the site lists addresses, a call from any other address answers 403.
 * - Once both pass, the token's `last_used_at` moves, and after the answer one
 *   audit row (actor type `vendor`) records the request and its status.
 *
 * The limiter may already have looked the token up
 * (VendorSettingsServiceProvider); its answer is reused.
 */
class EnsureVendorSettingsToken
{
    /** The request attribute that carries the accepted token. */
    public const ATTRIBUTE = 'vendor_settings_token';

    public const REFUSAL = 'The settings token is missing or not valid.';

    public const ADDRESS_REFUSAL = 'This address may not use the settings link.';

    public const PERMISSION = 'vendor_settings:manage';

    public function handle(Request $request, Closure $next): Response
    {
        $token = self::resolve($request);

        if ($token === null) {
            return response()->json(['message' => self::REFUSAL], 401);
        }

        if (! self::addressAllowed($request)) {
            return response()->json(['message' => self::ADDRESS_REFUSAL], 403);
        }

        VendorSettingsToken::query()->whereKey($token->getKey())->update(['last_used_at' => now()]);

        $response = $next($request);

        VendorSettingsAudit::request($request, $response->getStatusCode());

        return $response;
    }

    /** The active token the request's bearer value opens, its issuer still allowed; looked up once per request. */
    public static function resolve(Request $request): ?VendorSettingsToken
    {
        if (! $request->attributes->has(self::ATTRIBUTE.'_looked_up')) {
            $request->attributes->set(self::ATTRIBUTE.'_looked_up', true);
            $token = VendorSettingsToken::resolve($request->bearerToken());
            $request->attributes->set(self::ATTRIBUTE, $token !== null && self::issuer($token) !== null ? $token : null);
        }

        $token = $request->attributes->get(self::ATTRIBUTE);

        return $token instanceof VendorSettingsToken ? $token : null;
    }

    /** The token's issuer while they're active and hold `vendor_settings:manage`; the CRM's changes are saved as theirs. */
    public static function issuer(VendorSettingsToken $token): ?User
    {
        $user = $token->created_by === null ? null : User::query()->active()->find($token->created_by);

        return $user !== null && $user->can(self::PERMISSION) ? $user : null;
    }

    /** Whether the site's allow-list lets this request's address in (an empty list lets every address). */
    public static function addressAllowed(Request $request): bool
    {
        $allowed = VendorSettingsLink::peek()?->allowedIps() ?? [];

        return $allowed === [] || IpUtils::checkIp((string) $request->ip(), $allowed);
    }
}
