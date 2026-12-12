<?php

namespace App\Services\VendorSettings\Pages;

use App\Http\Requests\Cic\UpdateCicSettingsRequest;
use App\Models\CicSetting;
use App\Models\User;
use App\Services\Cic\CicSwitch;
use App\Services\Cic\Settings\CicSettingsService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings → CIC Reporting's general settings (contract §9). The provider code
 * and the MFI choice decide what the lender reports to CIC, so they are always
 * locked; the institution and contact details are editable only while CIC is
 * on. CIC's public keys and the product and code mappings stay on the site and
 * aren't listed. The file format is fixed, so it is a summary.
 */
final class CicPage extends SettingsPage
{
    public const REPORTED = 'Changes what is reported to CIC: edit it on the site.';

    public const CIC_OFF = 'CIC Reporting is off on this site: edit it on the site.';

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
        $on = app(CicSwitch::class)->enabled();
        $contact = fn (string $name, string $label): array => $on
            ? self::editable($name, $label, 'text', $setting?->{$name}, nullable: true)
            : self::locked($name, $label, 'text', $setting?->{$name}, self::CIC_OFF);

        return [
            self::locked('provider_code', 'Provider code', 'text', $setting?->provider_code, self::REPORTED),
            self::locked('is_mfi', 'Microfinance institution (MFI)', 'boolean', (bool) ($setting?->is_mfi ?? false), self::REPORTED),
            self::summary('format_version', 'File format', (string) ($setting?->format_version ?? CicSwitch::formatVersion())),
            $contact('institution_name', 'Institution name'),
            $contact('contact_name', 'Contact person'),
            $contact('contact_email', 'Contact email'),
            $contact('contact_phone', 'Contact phone'),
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
