<?php

namespace App\Services\Linda\Guides;

final class RecordPaymentGuide extends LindaGuide
{
    public const PAGE = ['title' => 'New Payment', 'parents' => ['Payments'], 'route' => '/payments', 'needsAnyOf' => ['payments:view'], 'needsAllOf' => []];

    /** The page itself also asks for this one; the menu list doesn't name it. */
    public const ALSO_NEEDS = ['loans:view'];

    protected const ACTIONS = [...self::ADDING, 'post', 'accept', 'receive', 'collect', 'magpost', 'tanggapin', 'tumanggap', 'pagtanggap', 'dawat', 'dawaton', 'modawat', 'pagdawat'];

    protected const THINGS = [
        'payment', 'loan payment', 'member payment', 'payment member', 'payment loan', 'loan payment member',
        'bayad', 'bayad loan', 'bayad member', 'bayad miyembro', 'bayad utang',
    ];

    protected const STEPS = [
        'Find the member in Members with Loans to Collect.',
        'Click Pay on the loan\'s row. Only staff who can record payments can do this.',
        'Check the Payment Date.',
        'Enter the Amount Paid.',
        'Choose the Payment Method. Any method but cash also needs a Reference Number.',
        'Click Post Payment.',
    ];
}
