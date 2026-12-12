<?php

namespace App\Providers;

use App\Services\VendorSettings\VendorCrmSignature;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The settings channel's own limiter, `vendor-settings` (Vendora Settings
 * Link, contract §8): 30 requests a minute per CRM key, keyed by the key id a
 * valid signature proves. A request that isn't validly signed is keyed by its
 * address instead, so forged requests share one bucket per address and never
 * spend the CRM's own 30.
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
            $verdict = VendorCrmSignature::verify($request);
            $key = $verdict['result'] === VendorCrmSignature::OK ? 'key:'.$verdict['key_id'] : 'ip:'.$request->ip();

            return Limit::perMinute(self::REQUESTS_PER_MINUTE)
                ->by('vendor-settings:'.$key)
                ->response(fn (Request $request, array $headers) => response()->json(['message' => self::TOO_MANY], 429, $headers));
        });
    }
}
