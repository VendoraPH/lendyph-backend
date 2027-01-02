<?php

namespace App\Services\Linda\Tools\Packs;

use App\Services\Linda\Answers\LoanApplicationsAnswer;

/** Loan applications: those waiting for approval, and counts by status. */
final class LoansPack extends LindaPack
{
    public static function tools(): array
    {
        return [LoanApplicationsAnswer::class];
    }

    public static function pages(): array
    {
        return [
            'loans_for_approval' => ['label' => 'Open For Approval', 'url' => '/loans?tab=for_review', 'needs' => ['loans:view']],
            'loans_draft' => ['label' => 'Open Draft Loans', 'url' => '/loans?tab=draft', 'needs' => ['loans:view']],
            'loans_approved' => ['label' => 'Open Approved Loans', 'url' => '/loans?tab=approved', 'needs' => ['loans:view']],
            'loans_rejected' => ['label' => 'Open Rejected Loans', 'url' => '/loans?tab=rejected', 'needs' => ['loans:view']],
        ];
    }
}
