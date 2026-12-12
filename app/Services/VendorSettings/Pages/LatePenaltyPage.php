<?php

namespace App\Services\VendorSettings\Pages;

use App\Models\LatePenaltySetting;

/** The monthly late penalty's start date (owner answers, 2026-11-11): money, so locked. */
final class LatePenaltyPage extends SettingsPage
{
    public function key(): string
    {
        return 'late_penalty';
    }

    public function label(): string
    {
        return 'Late penalty';
    }

    public function fields(): array
    {
        return [
            self::locked('monthly_from', 'Monthly penalty charged from', 'date', LatePenaltySetting::monthlyFrom()?->toDateString(), self::MONEY),
        ];
    }
}
