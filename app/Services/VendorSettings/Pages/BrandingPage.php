<?php

namespace App\Services\VendorSettings\Pages;

use App\Models\BrandingSetting;

/**
 * Settings → Branding: the organisation's name, address and contact print on
 * the statements, receipts and letters members get, so they are locked as
 * messaging (contract §9); the logo is a summary.
 */
final class BrandingPage extends SettingsPage
{
    public function key(): string
    {
        return 'branding';
    }

    public function label(): string
    {
        return 'Branding';
    }

    public function fields(): array
    {
        $setting = BrandingSetting::query()->first();

        return [
            self::locked('organization_name', 'Organization name', 'text', $setting?->organization_name, self::MESSAGING),
            self::locked('organization_address', 'Address', 'text', $setting?->organization_address, self::MESSAGING),
            self::locked('organization_contact', 'Contact', 'text', $setting?->organization_contact, self::MESSAGING),
            self::summary('logo', 'Logo', self::setOrNot($setting?->logo_path)),
        ];
    }
}
