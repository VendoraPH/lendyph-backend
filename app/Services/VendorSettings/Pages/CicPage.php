<?php

namespace App\Services\VendorSettings\Pages;

use App\Http\Requests\Cic\UpdateCicSettingsRequest;
use App\Models\CicSetting;
use App\Models\User;
use App\Services\Cic\CicSwitch;
use App\Services\Cic\Settings\CicSettingsService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings → CIC Reporting's general settings. CIC's public keys and the
 * product and code mappings stay on the site and aren't listed. The file
 * format is fixed, so it is a summary.
 */
final class CicPage extends SettingsPage
{
    public function __construct(private readonly CicSettingsService $service) {}

    public function key(): string
    {
        return 'cic';
    }

    public function label(): string
    {
        return 'CIC Reporting';
    }

    public function fields(): array
    {
        $setting = CicSetting::query()->orderBy('id')->first();

        return [
            self::editable('provider_code', 'Provider code', 'text', $setting?->provider_code, nullable: true),
            self::editable('is_mfi', 'Microfinance institution (MFI)', 'boolean', (bool) ($setting?->is_mfi ?? false)),
            self::summary('format_version', 'File format', (string) ($setting?->format_version ?? CicSwitch::formatVersion())),
            self::editable('institution_name', 'Institution name', 'text', $setting?->institution_name, nullable: true),
            self::editable('contact_name', 'Contact person', 'text', $setting?->contact_name, nullable: true),
            self::editable('contact_email', 'Contact email', 'text', $setting?->contact_email, nullable: true),
            self::editable('contact_phone', 'Contact phone', 'text', $setting?->contact_phone, nullable: true),
        ];
    }

    protected function form(): string
    {
        return UpdateCicSettingsRequest::class;
    }

    protected function save(FormRequest $form, User $by): void
    {
        /** @var UpdateCicSettingsRequest $form */
        $this->service->update($form->changes(), $by);
    }
}
