<?php

namespace App\Services\VendorSettings\Pages;

use App\Models\VendorUsageSetting;
use App\Services\Modules\FeatureSwitches;

/**
 * Settings → Vendora Billing Link: the feed and amount sharing are the site
 * administrator's own opt-in (S4), so they are locked with the same reasons as
 * their feature rows; the allow-list is a summary. The usage token and the
 * site's signing keys are never listed.
 */
final class VendorUsagePage extends SettingsPage
{
    public function key(): string
    {
        return 'vendor_usage';
    }

    public function label(): string
    {
        return 'Vendora Billing Link';
    }

    public function fields(): array
    {
        $setting = VendorUsageSetting::peek();
        $addresses = $setting?->allowedIps() ?? [];

        return [
            self::locked('enabled', 'Feed', 'boolean', (bool) $setting?->enabled, FeatureSwitches::LOCKED['billing_feed']['reason']),
            self::locked('amounts_shared', 'Share loan amounts', 'boolean', (bool) $setting?->amounts_shared, FeatureSwitches::LOCKED['billing_amounts']['reason']),
            self::summary('allowed_ips', 'Allowed addresses', $addresses === [] ? 'Any address' : self::countOf(count($addresses), 'address', 'addresses')),
        ];
    }
}
