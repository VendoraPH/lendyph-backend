<?php

namespace Tests\Traits;

use App\Models\AccountingAccount;
use App\Models\AccountingExpense;
use App\Models\AccountingJournal;
use App\Services\Accounting\BalanceSheetBuilder;
use App\Services\Accounting\CashFlowStatementBuilder;
use App\Services\Accounting\ExpenseRecorder;
use App\Services\Accounting\GeneralLedgerBuilder;
use App\Services\Accounting\IncomeStatementBuilder;
use App\Services\Accounting\JournalPoster;
use App\Services\Accounting\TrialBalanceBuilder;

/**
 * One expense of every kind the books held before the Expenses module, through
 * the real recorder, and every figure read from them. Needs PostsJournals'
 * chart, a signed-in super admin and today set to 2026-10-20 in Manila.
 */
trait RecordsEveryKindOfExpense
{
    protected function recordEveryKindOfExpense(): void
    {
        $recorder = app(ExpenseRecorder::class);
        $poster = app(JournalPoster::class);
        $noBranch = ['branch_id' => null];
        $cash = ['payment_account_id' => $this->account('1010')];

        $this->oldExpense('Paid', 250_000, $cash);
        $this->oldExpense('Unpaid, late', 150_050, ['due_date' => '2026-10-10']);
        $this->payOld($this->oldExpense('Partly paid', 400_000), 100_000);
        $this->oldExpense('Unpaid, no branch', 70_000, $noBranch);
        $this->oldExpense('Paid, no branch', 30_000, [...$noBranch, ...$cash]);

        $settled = $this->oldExpense('Settled in two payments', 80_000);
        $this->payOld($settled, 30_000);
        $this->payOld($settled, 50_000);

        $recorder->reverse($this->oldExpense('Paid, reversed', 50_000, $cash), 'Entered twice', $this->admin->id);
        $recorder->reverse($this->oldExpense('Unpaid, reversed', 60_000), 'Entered twice', $this->admin->id);

        $payment = $this->oldExpense('Payment reversed', 90_000);
        $this->payOld($payment, 40_000);
        $recorder->reversePayment($payment, $payment->payments()->sole(), 'Paid twice', $this->admin->id);

        // Reversed by hand and put back, before the Journals screen refused it.
        $standing = $this->oldExpense('Reversal reversed', 11_000);
        $reversal = $poster->reverse(AccountingJournal::findOrFail($standing->journal_id), '2026-10-20', null, $this->admin->id);
        $poster->reverse($reversal, '2026-10-20', null, $this->admin->id);

        AccountingExpense::factory()->create(['payee' => 'No journal', 'date' => '2026-10-05', 'branch_id' => $this->branch->id, 'amount' => 12_345]);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function oldExpense(string $payee, int $centavos, array $overrides = []): AccountingExpense
    {
        return app(ExpenseRecorder::class)->record([
            'date' => '2026-10-05',
            'payee' => $payee,
            'expense_account_id' => $this->account('5030'),
            'amount' => $centavos,
            'branch_id' => $this->branch->id,
            ...$overrides,
        ], $this->admin->id);
    }

    protected function payOld(AccountingExpense $expense, int $centavos): void
    {
        app(ExpenseRecorder::class)->pay($expense, [
            'date' => '2026-10-12', 'amount' => $centavos, 'account_id' => $this->account('1010'),
        ], $this->admin->id);
    }

    /**
     * The list's figures, the five statements and Profit Sharing, in centavos
     * (Profit Sharing in pesos).
     *
     * @return array<string, mixed>
     */
    protected function everyExpenseFigure(): array
    {
        $list = $this->getJson('/api/accounting/expenses?per_page=100')->assertOk();
        $income = app(IncomeStatementBuilder::class)->build('2026-01-01', '2026-10-20');
        $sheet = app(BalanceSheetBuilder::class)->build('2026-10-20');
        $cashFlow = app(CashFlowStatementBuilder::class)->build('2026-10-01', '2026-10-20');
        $sharing = $this->getJson('/api/reports/profit-sharing?cutoff_date=2026-10-20')->assertOk()->json('data.profit');
        $trial = app(TrialBalanceBuilder::class)->build('2026-10-20');

        return [
            'totals' => $list->json('meta.totals'),
            'stats' => $list->json('meta.stats'),
            'rows' => collect($list->json('data'))->sortBy('id')
                ->mapWithKeys(fn (array $row): array => [$row['payee'] => [$row['status'], $row['amount'], $row['amount_paid'], $row['amount_due']]])->all(),
            'trial_balance' => collect($trial['rows'])
                ->mapWithKeys(fn (array $row): array => [$row['account_code'] => [$row['debit'], $row['credit']]])->all(),
            'general_ledger' => collect(['1010', '2010', '5030'])->mapWithKeys(fn (string $code): array => [
                $code => app(GeneralLedgerBuilder::class)->build(AccountingAccount::findOrFail($this->account($code)), '2026-10-01', '2026-10-20', null, 1, 100)['meta'],
            ])->all(),
            'income_statement' => [$income['total_income'], $income['total_expenses'], $income['net_income']],
            'balance_sheet' => array_filter($sheet, is_int(...)),
            'cash_flow' => [$cashFlow['operating']['total'], $cashFlow['net_change'], $cashFlow['closing_cash'], $cashFlow['unexplained']],
            'profit_sharing' => $sharing,
        ];
    }
}
