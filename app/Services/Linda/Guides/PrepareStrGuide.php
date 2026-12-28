<?php

namespace App\Services\Linda\Guides;

/** An STR is prepared on its case's own page, which only the list of cases in the menu leads to. */
final class PrepareStrGuide extends LindaGuide
{
    public const PAGE = ['title' => 'Compliance Cases', 'parents' => ['AMLA Compliance'], 'route' => '/amla/cases', 'needsAnyOf' => ['amla:cases'], 'needsAllOf' => ['amla:view', 'branches:view_all']];

    public const ALSO_NEEDS = ['amla:str'];

    protected const ACTIONS = [
        'prepare', 'file', 'submit', 'report', 'ireport', 'ihanda', 'maghanda', 'andam', 'andamon', 'pagandam', 'ifile', 'isumite', 'pagfile', ...self::ADDING,
    ];

    protected const THINGS = ['str', 'SUSPICIOUS'];

    protected const STEPS = [
        'Click the case\'s reference. A case is opened from an alert, in AMLA Compliance → Alerts.',
        'Check the case\'s alerts, notes and evidence.',
        'Click Record decision and choose Suspicion established: an STR is due. Fill in Date suspicion was established and Reason, then click Record decision. Only staff who can approve AMLA reports can do this.',
        'Click Prepare STR, write what happened in order in Narrative, then click Prepare STR.',
        'Wait for the approval. Someone other than the person who prepared the report approves it, in AMLA Compliance → Suspicious Transactions (STR).',
        'After the approval, file the report on the AMLC portal. The app does not file it for you.',
        'Open the report in Suspicious Transactions (STR) and click Record filing step. Only staff who can record filings can do this.',
    ];
}
