<?php

namespace App\Services\Linda\Answers;

use App\Services\Linda\LindaIntent;
use App\Services\Linda\Tools\LindaTool;
use App\Services\Linda\Tools\LindaToolPeriod;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Which branch collected the most?": the Performance report's branch rows
 * (`by_branch`, every one of the user's branches, ₱0.00 where nothing
 * happened), ranked, with Past Due by the grace rule per branch.
 */
final class BranchPerformanceAnswer extends PerformanceAnswer
{
    public static function tool(): LindaTool
    {
        return new LindaTool(
            intent: LindaIntent::BranchPerformance,
            module: 'reports',
            permissions: ['reports:view'],
            subject: 'performance figures',
            promptLine: 'Comparing or ranking branches on loans: collections, releases, outstanding or past due. A branch ranking of savings is savings_summary. "Which branch collected the most?", "Ikumpara ang mga branch", "Unsang branch ang pinakadaghan og nakolekta?"',
            period: LindaToolPeriod::ThisMonth,
        );
    }

    protected function dimension(): string
    {
        return 'branch';
    }

    protected function plural(): string
    {
        return 'Branches';
    }

    protected function narrowToRow(Builder $loans, array $row): void
    {
        $loans->where('loans.branch_id', (int) $row['branch_id']);
    }

    protected function rowName(array $row): string
    {
        return (string) $row['branch_name'];
    }
}
