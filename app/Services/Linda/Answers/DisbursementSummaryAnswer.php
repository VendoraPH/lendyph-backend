<?php

namespace App\Services\Linda\Answers;

use App\Models\User;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLinks;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaScope;
use App\Services\Linda\LindaWording as W;
use App\Services\Linda\Tools\LindaTool;
use App\Services\Linda\Tools\LindaToolPeriod;
use App\Services\ReportService;

/**
 * "How much have we disbursed?": the Disbursement Summary's net disbursed
 * and loans released (ReportService::disbursementReport()), with the
 * principal released from the Releases List's totals
 * (ReportService::listOfReleasesTotals()), for the period, and the Member
 * Report's Average Loan Size for the same dates (`avg_loan_size`,
 * ReportService::borrowerReport(): the average principal of the loans
 * released in them).
 */
final class DisbursementSummaryAnswer extends Answer
{
    public function __construct(private readonly ReportService $reports) {}

    public static function tool(): LindaTool
    {
        return new LindaTool(
            intent: LindaIntent::DisbursementSummary,
            module: 'loans',
            permissions: ['reports:view'],
            subject: 'disbursement figures',
            promptLine: 'How much was released or disbursed as loans in a period. "How much did we release this week?", "Magkano ang nailabas noong isang buwan?", "Pila ang na-release niaging semana?"',
            period: LindaToolPeriod::ThisMonth,
            inOpenQuestions: true,
        );
    }

    public function build(User $user, LindaScope $scope, ?LindaPeriod $period, #[\SensitiveParameter] ?string $question = null): LindaReply
    {
        $period ??= LindaPeriod::named('this_month');

        $filters = [
            ...$scope->filters(),
            'date_from' => $period->from->toDateString(),
            'date_to' => $period->to->toDateString(),
        ];
        $report = $this->reports->disbursementReport($filters);
        $principal = $this->reports->listOfReleasesTotals($filters)['total_principal'];
        $average = $this->reports->borrowerReport($filters)['avg_loan_size'];
        $released = (int) $report['loans_released'];

        $answer = $released === 0
            ? 'No loans were released '.W::during($period).'. This covers '.$scope->label.'.'
            : self::sentence(W::during($period)).', '.W::count($released, 'loan').' '.($released === 1 ? 'was' : 'were')
                .' released '.W::forScope($scope).': '.W::money($principal).' in principal, or '
                .W::money($report['total_disbursed']).' net disbursed after deductions. The average loan size was '.W::money($average).'.';

        return $this->reply($answer, [
            LindaReply::stats([
                LindaReply::money('Net Disbursed', $report['total_disbursed']),
                LindaReply::number('Loans Released', $released),
                LindaReply::money('Principal Released', $principal),
                LindaReply::money('Average Loan Size', $average),
            ], self::sentence(W::during($period))),
        ], LindaLinks::forPeriod($user, $period, $scope->branchId, 'disbursement_report'));
    }
}
