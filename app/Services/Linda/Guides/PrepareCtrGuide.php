<?php

namespace App\Services\Linda\Guides;

final class PrepareCtrGuide extends LindaGuide
{
    public const PAGE = ['title' => 'CTR Candidates', 'parents' => ['AMLA Compliance'], 'route' => '/amla/ctr-candidates', 'needsAnyOf' => ['amla:ctr'], 'needsAllOf' => ['amla:view']];

    protected const ACTIONS = [
        'prepare', 'file', 'submit', 'report', 'ireport', 'ihanda', 'maghanda', 'andam', 'andamon', 'pagandam', 'ifile', 'isumite', 'pagfile', ...self::ADDING,
    ];

    protected const THINGS = ['ctr', 'COVERED'];

    protected const STEPS = [
        'Set the filters if you need them, then click Show.',
        'Click the candidate\'s reference and check its details.',
        'Click Prepare CTR, then Prepare CTR again to confirm.',
        'Wait for the approval. Someone other than the person who prepared the report approves it, in AMLA Compliance → Covered Transactions (CTR).',
        'After the approval, file the report on the AMLC portal. The app does not file it for you.',
        'Open the report in Covered Transactions (CTR) and click Record filing step. Only staff who can record filings can do this.',
    ];
}
