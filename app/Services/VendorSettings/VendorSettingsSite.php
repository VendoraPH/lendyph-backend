<?php

namespace App\Services\VendorSettings;

use App\Models\BrandingSetting;
use App\Models\User;
use App\Services\DeploymentIdentity;
use App\Services\VendorUsage\VendorUsageSite;

/**
 * The Vendora Settings Link on this site (contract §8): whether its deploy
 * set it up, who its changes are made as, and the site's name.
 */
final class VendorSettingsSite
{
    /** The code switch, `VENDOR_SETTINGS_ENABLED`. */
    public static function codeSwitchOn(): bool
    {
        return config('vendor_settings.enabled') === true;
    }

    /**
     * Whether the deploy set the channel up: the code switch on, at least one
     * CRM key trusted and a site host to sign for. Otherwise the channel
     * answers 404, which the CRM reads as "not set up on this site yet".
     */
    public static function channelOn(): bool
    {
        return self::codeSwitchOn() && VendorCrmSignature::keys() !== [] && VendorUsageSite::host() !== '';
    }

    /**
     * Who a change from Vendora CRM is made as: the site's primary super admin,
     * the lowest-id active super_admin (as CashReferences::owner()), or null
     * when the site has none.
     */
    public static function actingUser(): ?User
    {
        return User::query()
            ->active()
            ->whereHas('roles', fn ($roles) => $roles->where('name', 'super_admin'))
            ->orderBy('id')
            ->first();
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
