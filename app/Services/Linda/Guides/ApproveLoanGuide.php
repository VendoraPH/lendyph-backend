<?php

namespace App\Services\Linda\Guides;

/** Approving and releasing happen on the loan's own page, which only the list of loans in the menu leads to. */
final class ApproveLoanGuide extends LindaGuide
{
    public const PAGE = ['title' => 'All Loans', 'parents' => ['Loans'], 'route' => '/loans', 'needsAnyOf' => ['loans:view'], 'needsAllOf' => []];

    protected const ACTIONS = [
        'approve', 'release', 'aprubahan', 'iapprove', 'magapprove', 'irelease', 'magrelease',
        'aprobahan', 'aprobaran', 'pagaprobar', 'pagapprove', 'pagrelease',
    ];

    protected const THINGS = ['loan', 'loan application', 'application', 'application loan', 'member loan', 'loan member'];

    protected const STEPS = [
        'Click the For Approval tab.',
        'Click the loan\'s row.',
        'Check the loan\'s details.',
        'Click Approve & Forward. On the last approval the button is Confirm & Forward. Only the approver of the loan\'s current step can do this.',
        'Click Approve to confirm.',
        'When every approval is done, open the loan from the Approved tab.',
        'Click Release Loan. Only staff who can release loans can do this.',
        'Choose the Release Method.',
        'Check the amounts, then click Confirm Release. This can\'t be undone.',
    ];
}
