<?php

namespace App\Services\Linda\Guides;

final class LoanApplicationGuide extends LindaGuide
{
    public const PAGE = ['title' => 'New Application', 'parents' => ['Loans'], 'route' => '/loans/new', 'needsAnyOf' => ['loans:create'], 'needsAllOf' => ['loans:view']];

    protected const ACTIONS = [...self::ADDING, 'submit', 'file', 'apply', 'magsubmit', 'magapply', 'isumite', 'magsumite'];

    protected const THINGS = ['loan', 'loan application', 'application', 'application loan', 'loan member', 'loan application member', 'aplikasyon loan'];

    protected const STEPS = [
        'In Member & Co-Maker, choose the member. Only staff who can view members can do this.',
        'Click Next.',
        'In Loan Product & Terms, choose the loan product, then fill in the amount and the term.',
        'Click Next until you reach Deductions & Net Proceeds.',
        'Pick the Release Date.',
        'Click Next.',
        'Check the Amortization Schedule Preview.',
        'Click Submit Loan Application. The loan then goes for approval.',
    ];
}
