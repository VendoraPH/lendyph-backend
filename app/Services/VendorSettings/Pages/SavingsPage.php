<?php

namespace App\Services\VendorSettings\Pages;

use App\Models\SavingsSetting;

/**
 * Settings → Savings: the approval tiers decide who approves; dormancy and
 * the large-transaction alert govern members' money; the maturity notice days
 * are a list. So nothing here is editable from Vendora CRM.
 */
final class SavingsPage extends SettingsPage
{
    public function key(): string
    {
        return 'savings';
    }

    public function label(): string
    {
        return 'Savings';
    }

    public function fields(): array
    {
        $setting = SavingsSetting::query()->orderBy('id')->first() ?? new SavingsSetting(SavingsSetting::DEFAULTS);

        return [
            self::summary('tier1_limit', 'No approval needed up to', self::pesos($setting->tier1_limit), self::APPROVALS),
            self::summary('tier2_limit', 'One approver up to', self::pesos($setting->tier2_limit), self::APPROVALS),
            self::locked('tier3_checkers', 'Approvers above the second amount', 'integer', (int) $setting->tier3_checkers, self::APPROVALS),
            self::locked('dormancy_months', 'Dormant after (months without activity)', 'integer', (int) $setting->dormancy_months, self::MONEY),
            self::locked('dormancy_warning_days', 'Dormancy warning (days before)', 'integer', (int) $setting->dormancy_warning_days, self::MONEY),
            self::summary('large_transaction_alert', 'Large-transaction alert at', self::pesos($setting->large_transaction_alert), self::MONEY),
            self::summary('notice_days', 'Maturity notices (days before)', self::listInWords($setting->noticeDays())),
        ];
    }
}
