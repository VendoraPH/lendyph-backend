<?php

namespace App\Providers;

use App\Http\Middleware\VendorSettings\EnsureVendorSettingsToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The settings channel's own limiter, `vendor-settings` (contract §2): 30
 * requests a minute per settings token, keyed by the token's hash. A call
 * without an accepted token, or from an address the allow-list refuses, is
 * keyed by its address instead, so made-up tokens share one bucket and a
 * leaked token tried from a refused address never spends the CRM's own 30.
 *
 * The channel's routes are left out of the shared `api` limiter
 * (AppServiceProvider, by their `vendor-settings.*` name and their path), so
 * this is the only one that meters them.
 */
class VendorSettingsServiceProvider extends ServiceProvider
{
    public const REQUESTS_PER_MINUTE = 30;

    public const TOO_MANY = 'Too many settings requests. Wait a minute, then try again.';

    public function boot(): void
    {
        RateLimiter::for('vendor-settings', function (Request $request) {
            $token = EnsureVendorSettingsToken::resolve($request);
            $key = $token !== null && EnsureVendorSettingsToken::addressAllowed($request)
                ? 'token:'.$token->token_hash
                : 'ip:'.$request->ip();

            return Limit::perMinute(self::REQUESTS_PER_MINUTE)
                ->by('vendor-settings:'.$key)
                ->response(fn (Request $request, array $headers) => response()->json(['message' => self::TOO_MANY], 429, $headers));
        });
    }
}
