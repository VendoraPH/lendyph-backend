<?php

namespace App\Services\Linda\Guides;

final class TimeDepositGuide extends LindaGuide
{
    public const PAGE = ['title' => 'Time Deposits', 'parents' => ['Savings'], 'route' => '/savings/time-deposits', 'needsAnyOf' => ['savings:view'], 'needsAllOf' => []];

    protected const ACTIONS = [...self::ADDING, 'open', 'place', 'magopen', 'buksan', 'magbukas', 'pagbukas', 'abli', 'ablihan', 'moabli', 'pagabli'];

    protected const THINGS = ['time deposit', 'time deposit account', 'time deposit member', 'time deposit miyembro', 'account time deposit'];

    protected const STEPS = [
        'Click Place time deposit. Only staff who can add savings can do this.',
        'Choose the Member, the Product and the Term.',
        'Click Next.',
        'Enter the Amount placed.',
        'Choose how it was Paid by.',
        'Click Next.',
        'Check the details in Review.',
        'Click Place time deposit.',
    ];
}
