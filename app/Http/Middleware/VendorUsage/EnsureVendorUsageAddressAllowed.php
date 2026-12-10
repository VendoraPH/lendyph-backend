<?php

namespace App\Http\Middleware\VendorUsage;

use App\Models\VendorUsageSetting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The usage feed's optional allow-list (CRM sales wave S4, S4-L8): while the
 * site lists addresses (IPv4 or IPv6, or CIDR ranges), a call from any other
 * address answers 403. An empty list lets any address through. The CRM calls
 * the API directly, so `$request->ip()` is its own address.
 */
class EnsureVendorUsageAddressAllowed
{
    public const REFUSAL = 'This address may not read the usage feed.';

    public function handle(Request $request, Closure $next): Response
    {
        $allowed = VendorUsageSetting::peek()?->allowedIps() ?? [];

        if ($allowed !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowed)) {
            return response()->json(['message' => self::REFUSAL], 403);
        }

        return $next($request);
    }
}
