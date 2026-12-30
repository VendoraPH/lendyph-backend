<?php

namespace App\Services\Linda\Guides;

final class ReviewAlertGuide extends LindaGuide
{
    public const PAGE = ['title' => 'Alerts', 'parents' => ['AMLA Compliance'], 'route' => '/amla/alerts', 'needsAnyOf' => ['amla:alerts'], 'needsAllOf' => ['amla:view']];

    protected const ACTIONS = ['review', 'reviewhin', 'handle', 'close', 'assign', 'escalate', 'investigate', 'resolve', 'suriin', 'susihon', 'susiha'];

    protected const THINGS = ['alert', 'amla alert', 'compliance alert'];

    protected const STEPS = [
        'Set the filters if you need them, then click Show. The list starts with the open alerts.',
        'Click the alert\'s reference.',
        'Read Why it was raised, Risk indicators and Transactions.',
        'Click Assign to me, then Assign to me again to confirm.',
        'Click Start review, then Start review again to confirm.',
        'If it needs an investigation, click Open a case. Only staff who can work on cases can do this.',
        'If it doesn\'t, click Close with a reason, write the Reason, then click Close alert.',
    ];
}
