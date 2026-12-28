<?php

namespace App\Services\Linda\Guides;

final class ShareCapitalLedgerGuide extends LindaGuide
{
    public const PAGE = ['title' => 'Subsidiary Ledger', 'parents' => ['Share Capital'], 'route' => '/share-capital/ledger', 'needsAnyOf' => ['share_capital:view'], 'needsAllOf' => []];

    protected const ACTIONS = ['generate', 'print', 'download', 'export', 'create', 'make', 'produce', 'gumawa', 'gawa', 'kumuha', 'himo', 'maghimo', 'paghimo', 'kuha', 'pagkuha'];

    protected const THINGS = [
        'share capital subsidiary ledger', 'share capital subsidiary ledger member', 'share capital subsidiary ledger report',
        'subsidiary ledger', 'subsidiary ledger share capital', 'subsidiary ledger member', 'subsidiary ledger miyembro', 'member subsidiary ledger',
        'share capital ledger', 'share capital ledger member', 'ledger share capital', 'member share capital ledger',
    ];

    protected const STEPS = [
        'Type the member\'s name or ID in the search box.',
        'Click the member\'s row.',
        'Pick the dates in Date. For every entry, leave the dates empty.',
        'Click Download PDF to save the ledger, or Print Document to print it.',
    ];
}
