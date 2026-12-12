<?php

namespace App\Services\VendorSettings\Pages;

use App\Http\Requests\Dashboard\UpdateDashboardSettingsRequest;
use App\Models\DashboardSetting;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The executive dashboard's alert thresholds. Each changes only when an alert
 * shows, so the day, point and percentage thresholds are editable. The control
 * difference tolerance is a peso amount, so it is shown in words ("₱0.00") as a
 * money summary: Vendora CRM can't tell a peso decimal from a rate.
 */
final class DashboardPage extends SettingsPage
{
    public function key(): string
    {
        return 'dashboard';
    }

    public function label(): string
    {
        return 'Executive Dashboard alerts';
    }

    public function fields(): array
    {
        $row = DashboardSetting::query()->find(DashboardSetting::ROW_ID);
        $values = $row?->thresholds() ?? DashboardSetting::DEFAULTS;
        $fields = [];

        foreach (DashboardSetting::LABELS as $name => $label) {
            $fields[] = match (true) {
                in_array($name, DashboardSetting::DAY_FIELDS, true) => self::editable($name, $label, 'integer', (int) $values[$name]),
                in_array($name, DashboardSetting::PESO_FIELDS, true) => self::summary($name, $label.' (₱)', self::pesos($values[$name]), self::MONEY),
                default => self::editable($name, $label, 'decimal', (string) $values[$name]),
            };
        }

        return $fields;
    }

    protected function form(): string
    {
        return UpdateDashboardSettingsRequest::class;
    }

    protected function save(FormRequest $form, User $by): void
    {
        DashboardSetting::saveThresholds($form->validated(), $by);
    }
}
