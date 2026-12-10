<?php

namespace App\Http\Middleware\VendorUsage;

use App\Models\VendorUsageSetting;
use App\Models\VendorUsageToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The usage feed's optional allow-list (CRM sales wave S4, S4-L8): while the
 * site lists addresses (IPv4 or IPv6, or CIDR ranges), a call from any other
 * address answers 403. An empty list lets any address through. The CRM calls
 * the API directly, so `$request->ip()` is its own address.
 *
 * Only once the address passes does the accepted token's `last_used_at`
 * move, so a leaked token tried from a refused address never reads as used
 * (security review of #456).
 */
class EnsureVendorUsageAddressAllowed
{
    public const REFUSAL = 'This address may not read the usage feed.';

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::allows($request)) {
            return response()->json(['message' => self::REFUSAL], 403);
        }

        $token = $request->attributes->get(EnsureVendorUsageToken::ATTRIBUTE);

        if ($token instanceof VendorUsageToken) {
            VendorUsageToken::query()->whereKey($token->getKey())->update(['last_used_at' => now()]);
        }

        return $next($request);
    }

    /** Whether the site's allow-list lets this request's address read the feed (an empty list lets every address). */
    public static function allows(Request $request): bool
    {
        $allowed = VendorUsageSetting::peek()?->allowedIps() ?? [];

        return $allowed === [] || IpUtils::checkIp((string) $request->ip(), $allowed);
    }
}
