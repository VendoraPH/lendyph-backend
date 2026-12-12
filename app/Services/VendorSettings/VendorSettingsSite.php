<?php

namespace App\Services\VendorSettings;

use App\Models\BrandingSetting;
use App\Models\VendorSettingsLink;
use App\Services\DeploymentIdentity;
use App\Services\VendorUsage\VendorUsageSite;

/**
 * The Vendora Settings Link's switches and this site's name (contract §2):
 * the code switch (`VENDOR_SETTINGS_ENABLED`) and the site's own switch.
 */
final class VendorSettingsSite
{
    /** The code switch: off, the channel and the Settings Link section answer 404. */
    public static function codeSwitchOn(): bool
    {
        return config('vendor_settings.enabled') === true;
    }

    /** Both switches: only then does the channel answer. Never makes the link row. */
    public static function linkOn(): bool
    {
        return self::codeSwitchOn() && VendorSettingsLink::peek()?->enabled === true;
    }

    /**
     * The `site` block: the host Vendora's CRM knows this site by, its
     * organisation name (else the app's name) and the commit it serves.
     *
     * @return array{host: string, name: string, commit: string|null}
     */
    public static function describe(): array
    {
        $name = BrandingSetting::query()->value('organization_name');

        return [
            'host' => VendorUsageSite::host(),
            'name' => is_string($name) && trim($name) !== '' ? trim($name) : (string) config('app.name'),
            'commit' => (new DeploymentIdentity(base_path()))->toArray()['commit'],
        ];
    }
}
