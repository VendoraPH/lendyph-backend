<?php

namespace App\Services\VendorSettings\Pages;

use App\Http\Requests\Branding\UpdateBrandingRequest;
use App\Models\BrandingSetting;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/** Settings → Branding: the organisation's name, address and contact; the logo as a summary. */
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
            self::editable('organization_name', 'Organization name', 'text', $setting?->organization_name, nullable: true),
            self::editable('organization_address', 'Address', 'text', $setting?->organization_address, nullable: true),
            self::editable('organization_contact', 'Contact', 'text', $setting?->organization_contact, nullable: true),
            self::summary('logo', 'Logo', self::setOrNot($setting?->logo_path)),
        ];
    }

    protected function form(): string
    {
        return UpdateBrandingRequest::class;
    }

    protected function save(FormRequest $form, User $by): void
    {
        BrandingSetting::current()->update($form->validated());
    }
}
