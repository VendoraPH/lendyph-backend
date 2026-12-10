<?php

namespace App\Http\Middleware\VendorUsage;

use App\Models\VendorUsageToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The usage feed's token (CRM sales wave S4, S4-L7): a `vu_` bearer token
 * whose SHA-256 is an active (not revoked) row of `vendor_usage_tokens`.
 * Anything else, a staff or member Sanctum token included, answers the one
 * 401. A usage token isn't a Sanctum token, so it opens no other route.
 *
 * The limiter may already have looked the token up (VendorUsageServiceProvider);
 * its answer is reused. The token's `last_used_at` moves on each accepted call.
 */
class EnsureVendorUsageToken
{
    /** The request attribute that carries the accepted token. */
    public const ATTRIBUTE = 'vendor_usage_token';

    public const REFUSAL = 'The usage token is missing, revoked or wrong.';

    public function handle(Request $request, Closure $next): Response
    {
        $token = self::resolve($request);

        if ($token === null) {
            return response()->json(['message' => self::REFUSAL], 401);
        }

        VendorUsageToken::query()->whereKey($token->getKey())->update(['last_used_at' => now()]);
        $request->attributes->set(self::ATTRIBUTE, $token);

        return $next($request);
    }

    /** The active token the request's bearer value opens, looked up once per request. */
    public static function resolve(Request $request): ?VendorUsageToken
    {
        if (! $request->attributes->has(self::ATTRIBUTE.'_looked_up')) {
            $request->attributes->set(self::ATTRIBUTE.'_looked_up', true);
            $request->attributes->set(self::ATTRIBUTE, VendorUsageToken::resolve($request->bearerToken()));
        }

        $token = $request->attributes->get(self::ATTRIBUTE);

        return $token instanceof VendorUsageToken ? $token : null;
    }
}
