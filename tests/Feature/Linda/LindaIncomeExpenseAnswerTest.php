<?php

namespace Tests\Feature\Linda;

use App\Models\AccountingExpense;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaPeriod;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Tests\Traits\PostsJournals;

/**
 * Linda round 3, income and expenses for a period: the Income report's
 * totals (ReportService::incomeReport(), reports:view) and the Expenses &
 * Payables list's `meta.totals` (GET /accounting/expenses, expenses:view),
 * in the caller's branches. This month by default.
 */
class LindaIncomeExpenseAnswerTest extends LindaTopicTestCase
{
    use PostsJournals;

    private LindaPeriod $month;

    protected function setUp(): void
    {
        parent::setUp();
        // Mid-month, so "this month" is always more than one day: on the 1st it
        // is that day alone, and Linda rightly reads it "On …", not "From …".
        $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00', 'Asia/Manila'));
        $this->month = LindaPeriod::named('this_month');

        $main = $this->releaseTo($this->member($this->branch, 'Ana', 'Reyes'));
        $this->pay($main, 5000);
        $far = $this->releaseTo($this->member($this->far, 'Cora', 'Far'), 30000);
        $this->pay($far, 2500);

        $this->seedChartOfAccounts();
        $today = now()->toDateString();
        AccountingExpense::factory()->create(['date' => $today, 'branch_id' => $this->branch->id, 'amount' => 150000, 'amount_paid' => 150000, 'settlement_status' => 'paid']);
        AccountingExpense::factory()->create(['date' => $today, 'branch_id' => $this->far->id, 'amount' => 99950]);
        AccountingExpense::factory()->create(['date' => $today, 'branch_id' => null, 'amount' => 20000]);
        AccountingExpense::factory()->create(['date' => now()->subMonths(2)->toDateString(), 'branch_id' => $this->branch->id, 'amount' => 777700]);
    }

    /** @return array<string, int> */
    private function expenseTotals(?int $branchId = null, ?LindaPeriod $period = null): array
    {
        $period ??= $this->month;
        $query = http_build_query(array_filter([
            'from' => $period->from->toDateString(),
            'to' => $period->to->toDateString(),
            'branch_id' => $branchId,
        ]));

        return $this->getJson('/api/accounting/expenses?'.$query)->assertOk()->json('meta.totals');
    }

    public function test_income_equals_the_income_report_for_the_period(): void
    {
        foreach ([$this->headOffice(), $this->branchUser()] as $user) {
            $report = app(ReportService::class)->incomeReport($this->scopeOf($user, [
                'date_from' => $this->month->from->toDateString(),
                'date_to' => $this->month->to->toDateString(),
            ]));
            $reply = $this->ask($user, LindaIntent::IncomeSummary);
            $stats = $this->stats($reply);

            $this->assertSame('answered', $reply->outcome);
            $this->assertSame('IncomeSummaryAnswer', $reply->answerFunction);
            $this->assertEquals($report['total'], $stats['Total Income']);
            $this->assertEquals($report['interest_income'], $stats['Interest']);
            $this->assertEquals($report['penalty_income'], $stats['Penalties']);
            $this->assertEquals($report['processing_fees'], $stats['Processing Fees']);
            $this->assertEquals($report['service_fee'], $stats['Service Fees']);
            $this->assertEquals($report['other_fees'], $stats['Other Fees']);
            $this->assertGreaterThan(0, $report['interest_income']);
            $this->assertStringStartsWith('From '.$this->month->label.', income ', $reply->answer);
            $this->assertSame(
                ['/reports/income_report?'.http_build_query(['from' => $this->month->from->toDateString(), 'to' => $this->month->to->toDateString()])],
                $this->linkUrls($reply),
            );
        }

        $this->assertNotEquals(
            $this->stats($this->ask($this->headOffice(), LindaIntent::IncomeSummary))['Total Income'],
            $this->stats($this->ask($this->branchUser(), LindaIntent::IncomeSummary))['Total Income'],
        );
        $this->assertSame('denied', $this->ask($this->headOffice(['loans:view']), LindaIntent::IncomeSummary)->outcome);
    }

    public function test_expenses_equal_the_expenses_list_totals(): void
    {
        $head = $this->headOffice(['expenses:view', 'accounting:view']);
        $this->actingAs($head);
        $totals = $this->expenseTotals();

        $reply = $this->ask($head, LindaIntent::ExpenseSummary);
        $stats = $this->stats($reply);

        $this->assertSame('answered', $reply->outcome);
        $this->assertSame($totals['count'], $stats['Expenses']);
        $this->assertEquals($totals['amount'] / 100, $stats['Total Amount']);
        $this->assertEquals($totals['amount_paid'] / 100, $stats['Paid']);
        $this->assertEquals($totals['amount_due'] / 100, $stats['Still Due']);
        $this->assertSame(3, $totals['count']);
        $this->assertStringContainsString('3 expenses were recorded across all branches, totalling ₱2,699.50: ₱1,500.00 paid and ₱1,199.50 still due.', $reply->answer);
        $this->assertSame(['/accounting/expenses'], $this->linkUrls($reply));

        // A named branch narrows it; last month has none.
        $far = $this->ask($head, LindaIntent::ExpenseSummary, branch: 'Far');
        $this->assertSame($this->expenseTotals($this->far->id)['count'], $this->stats($far)['Expenses']);
        $this->assertSame(1, $this->stats($far)['Expenses']);
        $this->assertSame(0, $this->stats($this->ask($head, LindaIntent::ExpenseSummary, LindaPeriod::named('last_month')))['Expenses']);
    }

    /**
     * A reversed expense counts in no answer, as on the Expenses & Payables
     * list (finish run round 4; reversed from Expenses & Payables since round
     * 5).
     */
    public function test_an_expense_whose_journal_was_reversed_counts_in_no_expense_answer(): void
    {
        $this->actingAs($this->admin);
        $id = $this->postJson('/api/accounting/expenses', [
            'date' => now()->toDateString(), 'payee' => 'Entered twice', 'expense_account_id' => $this->account('5030'),
            'amount' => 500000, 'branch_id' => $this->branch->id,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/accounting/expenses/{$id}/reverse", ['reason' => 'Entered twice'])->assertOk();

        $head = $this->headOffice(['expenses:view', 'accounting:view']);
        $this->actingAs($head);
        $totals = $this->expenseTotals();
        $reply = $this->ask($head, LindaIntent::ExpenseSummary);
        $stats = $this->stats($reply);

        $this->assertSame(['count' => 3, 'amount' => 269950, 'amount_paid' => 150000, 'amount_due' => 119950], $totals);
        $this->assertSame($totals['count'], $stats['Expenses']);
        $this->assertEquals($totals['amount'] / 100, $stats['Total Amount']);
        $this->assertEquals($totals['amount_due'] / 100, $stats['Still Due']);
        $this->assertStringContainsString('3 expenses were recorded across all branches, totalling ₱2,699.50: ₱1,500.00 paid and ₱1,199.50 still due.', $reply->answer);
    }

    /** A draft isn't an expense yet and a voided one no longer is; one the opening balances hold still is. */
    public function test_drafts_and_voided_expenses_count_in_no_expense_answer(): void
    {
        $row = ['date' => now()->toDateString(), 'branch_id' => $this->branch->id, 'amount' => 500000];
        AccountingExpense::factory()->draft()->create($row);
        AccountingExpense::factory()->draft()->create([...$row, 'payment_account_id' => $this->account('1010')]);
        AccountingExpense::factory()->voided()->create($row);
        AccountingExpense::factory()->inOpeningBalances()->create([...$row, 'amount' => 100000]);

        $head = $this->headOffice(['expenses:view', 'accounting:view']);
        $this->actingAs($head);
        $reply = $this->ask($head, LindaIntent::ExpenseSummary);

        $this->assertSame(['count' => 4, 'amount' => 369950, 'amount_paid' => 150000, 'amount_due' => 219950], $this->expenseTotals());
        $this->assertStringContainsString('4 expenses were recorded across all branches, totalling ₱3,699.50: ₱1,500.00 paid and ₱2,199.50 still due.', $reply->answer);
    }

    /**
     * A reversed payment doesn't count as paid, so its amount is still due in
     * the answer, as on the Expenses & Payables list (finish run round 5).
     */
    public function test_a_reversed_payment_counts_as_still_due_in_the_expense_answer(): void
    {
        $this->actingAs($this->admin);
        $id = $this->postJson('/api/accounting/expenses', [
            'date' => now()->toDateString(), 'payee' => 'Paid twice', 'expense_account_id' => $this->account('5030'),
            'amount' => 500000, 'branch_id' => $this->branch->id,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/accounting/expenses/{$id}/pay", [
            'date' => now()->toDateString(), 'amount' => 200000, 'account_id' => $this->account('1010'),
        ])->assertOk();
        $payment = $this->getJson("/api/accounting/expenses/{$id}")->json('data.payments.0.id');
        $this->postJson("/api/accounting/expenses/{$id}/payments/{$payment}/reverse", ['reason' => 'Paid twice'])->assertOk();

        $head = $this->headOffice(['expenses:view', 'accounting:view']);
        $this->actingAs($head);
        $totals = $this->expenseTotals();
        $stats = $this->stats($this->ask($head, LindaIntent::ExpenseSummary));

        $this->assertSame(['count' => 4, 'amount' => 769950, 'amount_paid' => 150000, 'amount_due' => 619950], $totals);
        $this->assertEquals($totals['amount_paid'] / 100, $stats['Paid']);
        $this->assertEquals($totals['amount_due'] / 100, $stats['Still Due']);
    }

    public function test_a_branch_user_sees_only_their_branches_expenses_and_needs_the_permission(): void
    {
        $branchUser = $this->branchUser(['expenses:view', 'accounting:view']);
        $this->actingAs($branchUser);
        $totals = $this->expenseTotals();

        $stats = $this->stats($this->ask($branchUser, LindaIntent::ExpenseSummary));
        $this->assertSame($totals['count'], $stats['Expenses']);
        $this->assertSame(1, $stats['Expenses']);
        $this->assertEquals(1500, $stats['Total Amount']);

        $this->assertSame('denied', $this->ask($this->headOffice(['reports:view', 'accounting:view']), LindaIntent::ExpenseSummary)->outcome);
    }
}
