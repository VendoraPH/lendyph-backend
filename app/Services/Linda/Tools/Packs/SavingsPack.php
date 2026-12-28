<?php

namespace App\Services\Linda\Tools\Packs;

use App\Services\Linda\Answers\SavingsMaturitiesAnswer;

/** Savings: the time deposits maturing in a period. */
final class SavingsPack extends LindaPack
{
    public static function tools(): array
    {
        return [SavingsMaturitiesAnswer::class];
    }

    public static function pages(): array
    {
        return ['savings_maturities' => [
            'label' => 'Open Time Deposit Maturities',
            'url' => '/reports/time_deposit_maturities',
            'needs' => ['savings:view', 'reports:view'],
            'dated' => true,
            'by_branch' => true,
        ]];
    }
}
