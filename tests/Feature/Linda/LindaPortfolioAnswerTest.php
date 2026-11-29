<?php

namespace Tests\Feature\Linda;

use App\Models\LoanProduct;
use App\Models\PortfolioDailySnapshot;
use App\Services\Linda\LindaFacts;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaMatcher;
use App\Services\Linda\LindaPeriod;
use App\Services\ReportService;

/**
 * Linda round 3, portfolio questions: the Portfolio Summary report's figures
 * as of today (ReportService::loanBalanceSummary(), GET
 * /reports/loan-balance-summary), by branch, plus PAR 1 and PAR 90 from the
 * latest daily portfolio snapshot for a caller who sees every branch. A
 * question naming a product answers from the Loan Portfolio by Product report
 * (ReportService::portfolioByProduct(), GET /reports/portfolio-by-product).
 */
class LindaPortfolioAnswerTest extends LindaTopicTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->releaseTo($this->member($this->branch, 'Ana', 'Reyes'), 60000, now()->subMonths(3)->toDateString());
        $this->releaseTo($this->member($this->branch, 'Ben', 'Cruz'), 30000);
        $this->releaseTo($this->member($this->far, 'Cora', 'Far'), 24000);
    }

    public function test_the_figures_equal_the_portfolio_summary_with_each_branch(): void
    {
        $user = $this->headOffice();
        $reply = $this->ask($user, LindaIntent::PortfolioSummary);
        $summary = app(ReportService::class)->loanBalanceSummary($this->scopeOf($user));
        $stats = $this->stats($reply);

        $this->assertSame('answered', $reply->outcome);
        $this->assertSame('PortfolioSummaryAnswer', $reply->answerFunction);
        $this->assertEquals($summary['outstanding_principal'], $stats['Principal Balance']);
        $this->assertEquals($summary['total_outstanding'], $stats['Outstanding']);
        $this->assertEquals($summary['par_ratio'], $stats['PAR 30']);
        $this->assertEquals($summary['at_risk_amount'], $stats['Principal at Risk (PAR 30)']);
        $this->assertSame($summary['active_loans'], $stats['Active Loans']);
        $this->assertGreaterThan(0, $summary['at_risk_amount']);

        $rows = $this->rows($reply);
        foreach ($summary['by_branch'] as $branch) {
            $this->assertEquals($branch['outstanding_principal'], $rows[$branch['branch_name']]['Principal Balance']);
            $this->assertEquals($branch['total_outstanding'], $rows[$branch['branch_name']]['Outstanding']);
            $this->assertSame($branch['active_loan_count'], $rows[$branch['branch_name']]['Active Loans']);
        }

        $this->assertStringContainsString('As of today, ', $reply->answer);
        $this->assertStringContainsString('across all branches', $reply->answer);
        $this->assertStringContainsString('PAR 30 is '.number_format($summary['par_ratio'], 1).'%', $reply->answer);
        $this->assertSame(['/reports/portfolio_summary'], $this->linkUrls($reply));
    }

    public function test_a_branch_user_and_a_named_branch_narrow_it(): void
    {
        $branchUser = $this->branchUser();
        $own = $this->ask($branchUser, LindaIntent::PortfolioSummary);
        $this->assertEquals(
            app(ReportService::class)->loanBalanceSummary($this->scopeOf($branchUser))['outstanding_principal'],
            $this->stats($own)['Principal Balance'],
        );
        $this->assertStringNotContainsString('Far Branch', json_encode($own->toArray()));

        $head = $this->headOffice();
        $far = $this->ask($head, LindaIntent::PortfolioSummary, branch: 'Far');
        $farSummary = app(ReportService::class)->loanBalanceSummary($this->scopeOf($head, ['branch_id' => $this->far->id]));
        $this->assertEquals($farSummary['outstanding_principal'], $this->stats($far)['Principal Balance']);
        $this->assertStringContainsString('for Far Branch', $far->answer);
        $this->assertSame(['/reports/portfolio_summary?branch='.$this->far->id], $this->linkUrls($far));

        $this->assertSame('no_branch', $this->ask($branchUser, LindaIntent::PortfolioSummary, branch: 'Far')->outcome);
    }

    public function test_par_1_and_par_90_come_from_the_latest_snapshot_for_the_whole_cooperative_only(): void
    {
        PortfolioDailySnapshot::query()->create([
            'snapshot_date' => now()->subDays(3)->toDateString(),
            'overdue_loans_count' => 1, 'overdue_amount' => 1, 'total_outstanding' => 1, 'outstanding_principal' => 1,
            'par_1_amount' => 111.11, 'par_30_amount' => 222.22, 'par_90_amount' => 333.33,
        ]);
        $latest = PortfolioDailySnapshot::query()->create([
            'snapshot_date' => now()->subDay()->toDateString(),
            'overdue_loans_count' => 1, 'overdue_amount' => 1, 'total_outstanding' => 1, 'outstanding_principal' => 1,
            'par_1_amount' => 4500.25, 'par_30_amount' => 3000, 'par_90_amount' => 1250.5,
        ]);

        $head = $this->stats($this->ask($this->headOffice(), LindaIntent::PortfolioSummary));
        $this->assertEquals(4500.25, $head['PAR 1 (₱, last snapshot)']);
        $this->assertEquals(1250.5, $head['PAR 90 (₱, last snapshot)']);
        $this->assertSame($latest->snapshot_date->toDateString(), $head['Snapshot Date']);

        $this->assertArrayNotHasKey('PAR 1 (₱, last snapshot)', $this->stats($this->ask($this->branchUser(), LindaIntent::PortfolioSummary)));
        $this->assertArrayNotHasKey('PAR 1 (₱, last snapshot)', $this->stats($this->ask($this->headOffice(), LindaIntent::PortfolioSummary, branch: 'Main')));
    }

    public function test_it_needs_the_reports_permission_and_ignores_periods(): void
    {
        $this->assertSame('denied', $this->ask($this->headOffice(['loans:view', 'borrowers:view']), LindaIntent::PortfolioSummary)->outcome);

        $reply = $this->ask($this->headOffice(), LindaIntent::PortfolioSummary, LindaPeriod::named('last_month'));
        $this->assertStringContainsString('These figures are as of today', $reply->answer);
        $this->assertFalse(LindaIntent::PortfolioSummary->takesPeriod());
    }

    private const BY_PRODUCT = 'Show me the portfolio by product';

    public function test_by_product_equals_the_portfolio_by_product_report(): void
    {
        $user = $this->headOffice();
        $reply = $this->ask($user, LindaIntent::PortfolioSummary, question: self::BY_PRODUCT);
        $report = app(ReportService::class)->portfolioByProduct($this->scopeOf($user));
        $totals = $report['totals'];
        $stats = $this->stats($reply);

        $this->assertSame('answered', $reply->outcome);
        $this->assertSame('PortfolioSummaryAnswer', $reply->answerFunction);
        $this->assertSame(3, $totals['product_count']);
        $this->assertSame($totals['product_count'], $stats['Loan Products']);
        $this->assertEquals($totals['outstanding_principal'], $stats['Principal Balance']);
        $this->assertEquals($totals['total_outstanding'], $stats['Outstanding']);
        $this->assertEquals($totals['overdue_amount'], $stats['Overdue Amount']);
        $this->assertEquals($totals['par_ratio'], $stats['PAR 30']);

        // The same figures the endpoint answers, product by product, largest Principal Balance first.
        $endpoint = $this->actingAs($user)->getJson('/api/reports/portfolio-by-product')->assertOk()->json('data');
        $this->assertEquals($endpoint['totals']['outstanding_principal'], $stats['Principal Balance']);
        $rows = $this->rows($reply);
        $this->assertCount(3, $rows);
        foreach ($endpoint['products'] as $product) {
            $row = $rows[$product['product_name']];
            $this->assertEquals($product['outstanding_principal'], $row['Principal Balance']);
            $this->assertEquals($product['total_outstanding'], $row['Outstanding']);
            $this->assertEquals($product['overdue_amount'], $row['Overdue Amount']);
            $this->assertSame($product['loan_count'], $row['Loans']);
        }
        $principal = array_column(array_values($rows), 'Principal Balance');
        $sorted = $principal;
        rsort($sorted);
        $this->assertSame($sorted, $principal);

        $largest = collect($report['products'])->sortByDesc('outstanding_principal')->first();
        $this->assertStringContainsString('across 3 loan products', $reply->answer);
        $this->assertStringContainsString($largest['product_name'].' has the largest principal balance', $reply->answer);

        // The link opens the report on the whole book: the first release to today.
        $from = now()->subMonths(3)->toDateString();
        $today = LindaPeriod::today()->toDateString();
        $this->assertSame(["/reports/portfolio_by_product?from={$from}&to={$today}"], $this->linkUrls($reply));
        $dated = $this->actingAs($user)->getJson("/api/reports/portfolio-by-product?date_from={$from}&date_to={$today}")->assertOk()->json('data.totals');
        $this->assertEquals($dated['outstanding_principal'], $stats['Principal Balance']);
        $this->assertEquals($dated['total_outstanding'], $stats['Outstanding']);
    }

    public function test_by_product_follows_the_branch_scope_and_the_permission(): void
    {
        $branchUser = $this->branchUser();
        $own = $this->ask($branchUser, LindaIntent::PortfolioSummary, question: 'portfolio per product');
        $ownReport = app(ReportService::class)->portfolioByProduct($this->scopeOf($branchUser));
        $this->assertSame(2, $ownReport['totals']['product_count']);
        $this->assertEquals($ownReport['totals']['outstanding_principal'], $this->stats($own)['Principal Balance']);
        $this->assertCount(2, $this->rows($own));

        $head = $this->headOffice();
        $far = $this->ask($head, LindaIntent::PortfolioSummary, branch: 'Far', question: 'Portfolio by product sa Far');
        $farReport = app(ReportService::class)->portfolioByProduct($this->scopeOf($head, ['branch_id' => $this->far->id]));
        $this->assertEquals($farReport['totals']['outstanding_principal'], $this->stats($far)['Principal Balance']);
        $this->assertCount(1, $this->rows($far));
        $this->assertStringContainsString('for Far Branch', $far->answer);
        $this->assertStringContainsString('&branch='.$this->far->id, $this->linkUrls($far)[0]);

        $this->assertSame('denied', $this->ask($this->headOffice(['loans:view', 'borrowers:view']), LindaIntent::PortfolioSummary, question: self::BY_PRODUCT)->outcome);
    }

    public function test_by_product_lists_up_to_the_list_maximum(): void
    {
        config()->set('linda.list_max', 2);

        $reply = $this->ask($this->headOffice(), LindaIntent::PortfolioSummary, question: self::BY_PRODUCT);

        $this->assertCount(2, $this->rows($reply));
        $this->assertSame(3, $this->stats($reply)['Loan Products']);
        $this->assertStringContainsString('The 2 with the largest principal balance are listed.', $reply->answer);
    }

    public function test_the_matcher_and_the_chat_answer_by_product(): void
    {
        foreach ([self::BY_PRODUCT, 'Portfolio per loan product', 'Pakita ang portfolio kada produkto', 'portfolio breakdown by product'] as $question) {
            $this->assertSame(LindaIntent::PortfolioSummary, LindaMatcher::match($question)?->intent, $question);
        }

        config()->set('linda.enabled', true);
        config()->set('linda.driver', 'none');
        config()->set('linda.model', 'claude-haiku-5-5');
        config()->set('linda.monthly_cap', '1000.00');
        config()->set('linda.usd_to_php', '62.00');
        $user = $this->headOffice(['reports:view', 'loans:view', 'borrowers:view', 'linda:use']);

        $response = $this->actingAs($user)->postJson('/api/linda/chat', ['message' => self::BY_PRODUCT])->assertOk();

        $this->assertSame('portfolio_summary', $response->json('data.intent'));
        $this->assertStringContainsString('across 3 loan products', (string) $response->json('data.answer'));
        $this->assertStringStartsWith('/reports/portfolio_by_product?', $response->json('data.links.0.url'));
    }

    /** An open question's pack never carries the product breakdown: nothing new reaches the model. */
    public function test_the_open_question_pack_holds_no_product_names(): void
    {
        $pack = app(LindaFacts::class)->build($this->headOffice(), LindaPeriod::named('this_month'), null, [LindaIntent::PortfolioSummary]);
        $encoded = json_encode($pack['facts'], JSON_UNESCAPED_UNICODE);

        foreach (LoanProduct::query()->pluck('name') as $name) {
            $this->assertStringNotContainsString((string) $name, (string) $encoded);
        }
    }
}
