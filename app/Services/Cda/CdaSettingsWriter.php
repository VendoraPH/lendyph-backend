<?php

namespace App\Services\Cda;

use App\Http\Resources\Cda\CdaPresenter;
use App\Models\CdaSetting;
use App\Models\User;
use App\Services\Accounting\Money;

/**
 * Saves Settings → CDA's validated values (UpdateCdaSettingsRequest): asset
 * size bounds as two-decimal amounts, reminder days as whole numbers. A save
 * that changes nothing writes nothing; CdaSetting's own audit rows record the
 * rest. The CDA settings page and Vendora CRM's settings channel both save
 * through here.
 */
final class CdaSettingsWriter
{
    /** @param  array<string, mixed>  $changes */
    public static function save(array $changes, User $by): CdaSetting
    {
        $settings = CdaSetting::current();

        if (isset($changes['asset_class_thresholds'])) {
            $changes['asset_class_thresholds'] = array_map(
                fn ($value) => CdaPresenter::money((int) Money::toCentavos((string) $value)),
                $changes['asset_class_thresholds'],
            );
        }

        if (isset($changes['reminder_days'])) {
            $changes['reminder_days'] = array_values(array_map('intval', $changes['reminder_days']));
        }

        $settings->fill($changes);

        if ($settings->isDirty()) {
            $settings->forceFill(['updated_by' => $by->id])->save();
        }

        return $settings;
    }
}
