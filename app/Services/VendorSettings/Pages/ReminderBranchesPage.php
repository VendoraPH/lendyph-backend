<?php

namespace App\Services\VendorSettings\Pages;

use App\Models\ReminderBranchSetting;

/** Reminders' per-branch details: per-branch values, so a summary. */
final class ReminderBranchesPage extends SettingsPage
{
    public function key(): string
    {
        return 'reminder_branches';
    }

    public function label(): string
    {
        return 'Reminders by branch';
    }

    public function fields(): array
    {
        $own = ReminderBranchSetting::query()->where('use_company_default', false)->count();

        return [
            self::summary('branches', 'Branches with their own reminder details', $own === 0 ? 'None: every branch uses the company details' : self::countOf($own, 'branch', 'branches').' set'),
        ];
    }
}
