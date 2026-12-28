<?php

namespace App\Services\Linda\Answers;

use App\Models\Loan;
use App\Models\PortfolioDailySnapshot;
use App\Models\User;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLinks;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaScope;
use App\Services\Linda\LindaText;
use App\Services\Linda\LindaWording as W;
use App\Services\Linda\Tools\LindaTool;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "What is our PAR 30?", "How big is our loan portfolio?": the Portfolio
 * Summary report's figures as of today (ReportService::loanBalanceSummary(),
 * no dates): Principal Balance (`outstanding_principal`), Outstanding
 * (`total_outstanding`), PAR 30 (`par_ratio`, `at_risk_amount`) and active
 * loans, with each branch's row. It needs `reports:view`, as the report does.
 *
 * PAR 1 and PAR 90 are kept only in the daily portfolio snapshot
 * (`portfolio:snapshot`), which covers the whole cooperative, so they are
 * shown, as the snapshot's peso amounts and its date, only to a caller who
 * sees every branch and named none: the dashboard's rule for past snapshot
 * points.
 *
 * "Show me the portfolio by product" (a question naming a product) answers
 * from the Loan Portfolio by Product report instead
 * (ReportService::portfolioByProduct(), GET /reports/portfolio-by-product),
 * with the same permission and branch scope: its totals, and up to
 * `linda.list_max` products by Principal Balance. It is the whole book as
 * of today, so its link opens the report from the scope's first release to
 * today.
 */
final class PortfolioSummaryAnswer extends Answer
{
    /** Words that ask for the portfolio by loan product, in cleaned text. */
    private const PRODUCT_WORDS = ['product', 'products', 'produkto', 'produktos'];

    public function __construct(private readonly ReportService $reports) {}

    public static function tool(): LindaTool
    {
        return new LindaTool(
            intent: LindaIntent::PortfolioSummary,
            module: 'reports',
            permissions: ['reports:view'],
            subject: 'portfolio figures',
            promptLine: 'The loan portfolio: its size, portfolio at risk (PAR), by product. "What is our PAR 30?", "portfolio by product", "Pila ang PAR nato?"',
            inOpenQuestions: true,
        );
    }

    public function build(User $user, LindaScope $scope, ?LindaPeriod $period, #[\SensitiveParameter] ?string $question = null): LindaReply
    {
        if ($question !== null && array_intersect(LindaText::words(LindaText::clean($question)), self::PRODUCT_WORDS) !== []) {
            return $this->byProduct($user, $scope, $period);
        }

        $summary = $this->reports->loanBalanceSummary($scope->filters());
        $active = (int) $summary['active_loans'];

        $answer = W::asOfToday().', the loan portfolio '.W::forScope($scope).' has '.W::money($summary['outstanding_principal'])
            .' in principal balance and '.W::money($summary['total_outstanding']).' outstanding in all, on '
            .W::count($active, 'active loan').'. PAR 30 is '.W::rate($summary['par_ratio']).' ('.W::money($summary['at_risk_amount'])
            .' of principal on loans more than 30 days past due).';

        $items = [
            LindaReply::money('Principal Balance', $summary['outstanding_principal']),
            LindaReply::money('Outstanding', $summary['total_outstanding']),
            LindaReply::percent('PAR 30', $summary['par_ratio']),
            LindaReply::money('Principal at Risk (PAR 30)', $summary['at_risk_amount']),
            LindaReply::number('Active Loans', $active),
        ];

        $snapshot = $scope->branchIds === null && $scope->branchId === null
            ? PortfolioDailySnapshot::query()->latest('snapshot_date')->first()
            : null;

        if ($snapshot !== null) {
            $day = $snapshot->snapshot_date->toDateString();
            $answer .= ' At the last daily snapshot ('.W::date($day).'), PAR 1 was '.W::money((string) $snapshot->par_1_amount)
                .' and PAR 90 was '.W::money((string) $snapshot->par_90_amount).' of principal.';
            $items[] = LindaReply::money('PAR 1 (₱, last snapshot)', (string) $snapshot->par_1_amount);
            $items[] = LindaReply::money('PAR 90 (₱, last snapshot)', (string) $snapshot->par_90_amount);
            $items[] = LindaReply::date('Snapshot Date', $day);
        }

        if ($period !== null) {
            $answer .= ' '.W::todayOnly();
        }

        $blocks = [LindaReply::stats($items, W::asOfToday())];

        $branches = collect($summary['by_branch']);
        if ($branches->count() > 1) {
            $blocks[] = LindaReply::list('Portfolio by branch', $branches
                ->sortBy([['outstanding_principal', 'desc'], ['branch_name', 'asc']])
                ->take(max(1, (int) config('linda.list_max', 10)))
                ->map(fn (array $row) => [
                    'title' => (string) $row['branch_name'],
                    'fields' => [
                        LindaReply::money('Principal Balance', $row['outstanding_principal']),
                        LindaReply::money('Outstanding', $row['total_outstanding']),
                        LindaReply::number('Active Loans', (int) $row['active_loan_count']),
                    ],
                ])
                ->values()
                ->all());
        }

        return $this->reply($answer, $blocks, LindaLinks::forPeriod($user, null, $scope->branchId, 'portfolio_summary'));
    }

    /** The Loan Portfolio by Product report's totals and its products with the largest Principal Balance. */
    private function byProduct(User $user, LindaScope $scope, ?LindaPeriod $period): LindaReply
    {
        $report = $this->reports->portfolioByProduct($scope->filters());
        $totals = $report['totals'];
        $products = collect($report['products'])
            ->sortBy([['outstanding_principal', 'desc'], ['product_name', 'asc'], ['product_id', 'asc']])
            ->values();
        $shown = $products->take(max(1, (int) config('linda.list_max', 10)));

        $answer = W::asOfToday().', the loan portfolio '.W::forScope($scope).' has '.W::money($totals['outstanding_principal'])
            .' in principal balance and '.W::money($totals['total_outstanding']).' outstanding in all, across '
            .W::count((int) $totals['product_count'], 'loan product').'.';

        $largest = $products->first();
        if ($largest !== null && (float) $largest['outstanding_principal'] > 0) {
            $answer .= ' '.$largest['product_name'].' has the largest principal balance, '.W::money($largest['outstanding_principal']).'.';
        }

        if ($products->count() > $shown->count()) {
            $answer .= ' The '.$shown->count().' with the largest principal balance are listed.';
        }

        if ($period !== null) {
            $answer .= ' '.W::todayOnly();
        }

        $blocks = [LindaReply::stats([
            LindaReply::number('Loan Products', (int) $totals['product_count']),
            LindaReply::money('Principal Balance', $totals['outstanding_principal']),
            LindaReply::money('Outstanding', $totals['total_outstanding']),
            LindaReply::money('Overdue Amount', $totals['overdue_amount']),
            LindaReply::percent('PAR '.(int) $report['par_threshold_days'], $totals['par_ratio']),
        ], W::asOfToday())];

        if ($shown->isNotEmpty()) {
            $blocks[] = LindaReply::list('Portfolio by product', $shown->map(fn (array $row) => [
                'title' => (string) $row['product_name'],
                'fields' => [
                    LindaReply::money('Principal Balance', $row['outstanding_principal']),
                    LindaReply::money('Outstanding', $row['total_outstanding']),
                    LindaReply::money('Overdue Amount', $row['overdue_amount']),
                    LindaReply::number('Loans', (int) $row['loan_count']),
                ],
            ])->all());
        }

        return $this->reply($answer, $blocks, LindaLinks::forPeriod($user, $this->wholeBook($scope), $scope->branchId, 'portfolio_by_product'));
    }

    /**
     * The scope's first release to today, so the report's release-date
     * controls open on the whole book; null when nothing was released or the
     * span is over the 10 years a report reads. The report's own statuses
     * and branch filter.
     */
    private function wholeBook(LindaScope $scope): ?LindaPeriod
    {
        $branchIds = $scope->branchId !== null ? [$scope->branchId] : $scope->branchIds;

        $first = DB::table('loans')
            ->whereIn('status', Loan::EVER_RELEASED_STATUSES)
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->min('released_at');

        if ($first === null) {
            return null;
        }

        return LindaPeriod::between(CarbonImmutable::parse(substr((string) $first, 0, 10)), LindaPeriod::today());
    }
}
