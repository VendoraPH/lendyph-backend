<?php

namespace App\Services\Linda\Guides;

final class NewMemberGuide extends LindaGuide
{
    public const PAGE = ['title' => 'New Member', 'parents' => ['Members'], 'route' => '/borrowers/new', 'needsAnyOf' => ['borrowers:create'], 'needsAllOf' => ['borrowers:view']];

    protected const ACTIONS = [...self::ADDING, 'enroll', 'rehistro', 'irehistro', 'magrehistro', 'pagrehistro', 'iparehistro'];

    protected const THINGS = ['member', 'miyembro', 'membro', 'borrower'];

    protected const STEPS = [
        'Fill in the Personal Information.',
        'Click Next.',
        'Fill in each part that follows, and click Next after each one.',
        'In Valid IDs, click Add ID to add the member\'s ID.',
        'Click Create Member.',
        'If Similar Member Found opens, check that the member isn\'t in the list already.',
    ];
}
