<?php

namespace Tests\Feature\Accounting\Expenses;

use App\Models\ModuleSwitch;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use Tests\Traits\PostsJournals;
use Tests\Traits\RecordsEveryKindOfExpense;
use Tests\Traits\SetupLendyPH;

/**
 * Expenses recorded before the Expenses module read the same with it, centavo
 * for centavo, whether `expenses_module` is off or on. The figures below were
 * read from the code before the module's columns existed.
 */
class ExistingExpensesUnchangedTest extends TestCase
{
    use PostsJournals, RecordsEveryKindOfExpense, SetupLendyPH;

    private const FIGURES = [
        'totals' => ['count' => 9, 'amount' => 1_093_395, 'amount_paid' => 460_000, 'amount_due' => 633_395],
        'stats' => ['unpaid' => 4, 'partially_paid' => 1, 'paid' => 3, 'overdue' => 1, 'reversed' => 2],
        // Status, amount, paid, due.
        'rows' => [
            'Paid' => ['paid', 250_000, 250_000, 0],
            'Unpaid, late' => ['overdue', 150_050, 0, 150_050],
            'Partly paid' => ['partially_paid', 400_000, 100_000, 300_000],
            'Unpaid, no branch' => ['unpaid', 70_000, 0, 70_000],
            'Paid, no branch' => ['paid', 30_000, 30_000, 0],
            'Settled in two payments' => ['paid', 80_000, 80_000, 0],
            'Paid, reversed' => ['reversed', 50_000, 0, 0],
            'Unpaid, reversed' => ['reversed', 60_000, 0, 0],
            'Payment reversed' => ['unpaid', 90_000, 0, 90_000],
            'Reversal reversed' => ['unpaid', 11_000, 0, 11_000],
            'No journal' => ['unpaid', 12_345, 0, 12_345],
        ],
        // Debit, credit.
        'trial_balance' => ['1010' => [0, 460_000], '2010' => [0, 621_050], '5030' => [1_081_050, 0]],
        'general_ledger' => [
            '1010' => ['opening_balance' => 0, 'closing_balance' => -460_000, 'total_debit' => 90_000, 'total_credit' => 550_000],
            '2010' => ['opening_balance' => 0, 'closing_balance' => 621_050, 'total_debit' => 291_000, 'total_credit' => 912_050],
            '5030' => ['opening_balance' => 0, 'closing_balance' => 1_081_050, 'total_debit' => 1_202_050, 'total_credit' => 121_000],
        ],
        // Income, expenses, net.
        'income_statement' => [0, 1_081_050, -1_081_050],
        'balance_sheet' => [
            'total_assets' => -460_000, 'total_liabilities' => 621_050, 'total_equity' => -1_081_050,
            'total_liabilities_and_equity' => -460_000, 'current_year_earnings' => -1_081_050, 'prior_period_earnings' => 0, 'difference' => 0,
        ],
        // Operating, net change, closing cash, unexplained.
        'cash_flow' => [-280_000, -460_000, -460_000, 0],
        // In pesos.
        'profit_sharing' => [
            'interest_income' => 0, 'penalty_income' => 0, 'processing_fees' => 0, 'service_fee' => 0, 'other_fees' => 0,
            'lending_fees' => 0, 'lending_income' => 0, 'expenses' => 10_810.5, 'allowance_for_credit_losses' => 0,
            'principal_written_off' => 0, 'written_off_covered' => 0, 'losses' => 0, 'distributable_profit' => -10_810.5,
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00:00', 'Asia/Manila'));
        $this->seedAndLogin();
        $this->seedChartOfAccounts();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_every_figure_of_the_expenses_recorded_before_is_the_same(bool $moduleOn): void
    {
        ModuleSwitch::query()->create(['key' => 'expenses_module', 'enabled' => $moduleOn]);
        $this->recordEveryKindOfExpense();

        $this->assertSame(self::FIGURES, $this->everyExpenseFigure());
    }
}
