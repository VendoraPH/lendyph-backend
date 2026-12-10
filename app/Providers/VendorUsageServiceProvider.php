<?php

namespace App\Providers;

use App\Http\Middleware\VendorUsage\EnsureVendorUsageToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The usage feed's own limiter, `vendor-usage` (CRM sales wave S4, S4-L6):
 * 30 reads a minute per usage token, keyed by the token's hash. A call
 * without an active token is keyed by its address instead, so made-up tokens
 * share one bucket and can't each get a fresh one.
 *
 * The feed's routes are left out of the shared `api` limiter
 * (AppServiceProvider, by their `vendor-usage.*` name and their path), so
 * this is the only one that meters them.
 */
class VendorUsageServiceProvider extends ServiceProvider
{
    public const READS_PER_MINUTE = 30;

    public const TOO_MANY = 'Too many usage reads. Wait a minute, then try again.';

    public function boot(): void
    {
        RateLimiter::for('vendor-usage', function (Request $request) {
            $token = EnsureVendorUsageToken::resolve($request);
            $key = $token === null ? 'ip:'.$request->ip() : 'token:'.$token->token_hash;

            return Limit::perMinute(self::READS_PER_MINUTE)
                ->by('vendor-usage:'.$key)
                ->response(fn (Request $request, array $headers) => response()->json(['message' => self::TOO_MANY], 429, $headers));
        });
    }
}
