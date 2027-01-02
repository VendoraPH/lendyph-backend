<?php

namespace App\Services\Linda\Guides;

/** The app screens everyone against the uploaded lists; staff keep the lists current and decide each match. */
final class ScreenMemberGuide extends LindaGuide
{
    public const PAGE = ['title' => 'Screening', 'parents' => ['AMLA Compliance'], 'route' => '/amla/screening', 'needsAnyOf' => ['amla:screening'], 'needsAllOf' => ['amla:view', 'branches:view_all']];

    protected const ACTIONS = ['screen', 'screening', 'iscreen', 'magscreen', 'pagscreen'];

    protected const THINGS = [
        'member', 'miyembro', 'myembro', 'borrower', 'customer', 'client', 'kliyente',
        'member against watchlist', 'member against watch list', 'miyembro against watchlist',
    ];

    protected const STEPS = [
        'Click the Watchlists tab. The app checks members, walk-ins and co-makers against the lists uploaded there, on its own, after they are added or changed.',
        'To use a new list, pick its file and click Upload. To check everyone again, click Rescreen everyone. Both are done on the next screening run.',
        'Click the Matches tab. It starts with the matches still waiting for a decision.',
        'Click the person\'s name, then read Why it was matched and the details of the listed person.',
        'Click Confirm match, or Clear as a false positive.',
        'Write the Reason, then confirm. This can\'t be undone.',
    ];
}
