<?php

namespace App\Services\VendorUsage;

use App\Models\VendorUsageSetting;

/**
 * The Vendora Billing Link's switches and this site's name (CRM sales wave
 * S4, S4-L12): the code switch (`VENDOR_USAGE_ENABLED`) and the site's own
 * switch, and the host the feed and the signed CSV name.
 */
final class VendorUsageSite
{
    /** The code switch: off, the feed and the settings page answer 404. */
    public static function codeSwitchOn(): bool
    {
        return config('vendor_usage.enabled') === true;
    }

    /** Both switches: only then does the feed answer. Never makes the settings row. */
    public static function feedOn(): bool
    {
        return self::codeSwitchOn() && VendorUsageSetting::peek()?->enabled === true;
    }

    /**
     * This site's host as Vendora's CRM knows it (mcc.lendyph.com):
     * `VENDOR_USAGE_SITE_HOST`, else APP_URL's host without a leading `api.`.
     */
    public static function host(): string
    {
        $configured = config('vendor_usage.site_host');

        if (is_string($configured) && trim($configured) !== '') {
            return strtolower(rtrim(trim($configured), '.'));
        }

        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return str_starts_with($host, 'api.') ? substr($host, 4) : $host;
    }

    /** The feed's address: `VENDOR_USAGE_FEED_URL`, else `https://api.<host>/api/vendor-usage/v1`. */
    public static function feedUrl(): string
    {
        $configured = config('vendor_usage.feed_url');

        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }

        return 'https://api.'.self::host().'/api/vendor-usage/v1';
    }
}
