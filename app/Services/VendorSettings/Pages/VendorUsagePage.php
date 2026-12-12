<?php

namespace App\Services\VendorSettings\Pages;

use App\Models\VendorUsageSetting;
use App\Models\VendorUsageToken;

/**
 * The usage feed's setup (the Vendora Billing Link). Its feed and amount
 * sharing are the editable `feature.billing_feed` and `feature.billing_amounts`
 * rows (contract §8), so this page lists only what they don't: the feed's
 * allow-list and whether a usage token is active, as summaries. The token and
 * the site's signing keys are never listed.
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
        $addresses = VendorUsageSetting::peek()?->allowedIps() ?? [];
        $token = VendorUsageToken::query()->active()->latest('id')->first();

        return [
            self::summary('allowed_ips', 'Allowed addresses', $addresses === [] ? 'Any address' : self::countOf(count($addresses), 'address', 'addresses')),
            self::summary('reader', 'Usage token', $token === null ? 'None active' : 'Active since '.$token->issued_at?->timezone('Asia/Manila')->format('M j, Y')),
        ];
    }
}
