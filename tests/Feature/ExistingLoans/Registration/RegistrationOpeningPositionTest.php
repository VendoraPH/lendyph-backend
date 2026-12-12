<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\AccountingJournal;
use App\Models\AccountingJournalLine;
use App\Models\Loan;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\OpeningBalancePoster;
use App\Services\RepaymentService;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;
use Tests\Traits\PostsJournals;

/**
 * Plan §7.1, accounting tests 19–20 (§3.5, D4): one opening-position journal,
 * principal only, Dr loans receivable / Cr 3050, only when the loan is not
 * already in the finalised opening balances; skipped with no chart.
 */
class RegistrationOpeningPositionTest extends TestCase
{
    use BuildsRegistrations;
    use PostsJournals;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_no_chart_posts_nothing(): void
    {
        $this->registered();

        $this->assertSame(0, AccountingJournal::query()->count());
    }

    public function test_the_opening_position_posts_principal_once_only_when_not_already_in_the_opening_balances(): void
    {
        $this->seedChartOfAccounts();

        // No finalised opening balances yet: nothing posts.
        $this->registered(['external_loan_no' => 'OLD-0001']);
        $this->assertSame(0, AccountingJournal::query()->where('source', 'existing_loan')->count());

        $this->finaliseOpeningBalances('2026-06-30');

        // Once they exist, the answer is required.
        $id = $this->draft(['external_loan_no' => 'OLD-0002', 'confirm_duplicate' => true]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $this->confirm($id)->assertUnprocessable()
            ->assertJsonPath('errors.in_opening_balances.0', 'Say whether this loan\'s balance is already in the opening balances (as of Jun 30, 2026).');

        // Already in them: nothing posts.
        $this->confirm($id, body: ['in_opening_balances' => true])->assertCreated();
        $this->assertSame(0, AccountingJournal::query()->where('source', 'existing_loan')->count());

        // Not in them: Dr loans receivable / Cr 3050 for the principal owed.
        $id = $this->draft(['external_loan_no' => 'OLD-0003', 'confirm_duplicate' => true]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $loanId = $this->confirm($id, body: ['in_opening_balances' => false])->assertCreated()->json('data.id');

        $journal = AccountingJournal::query()->where('source', 'existing_loan')->sole();
        $this->assertSame('posted', $journal->status);
        $this->assertSame('2026-12-09', Carbon::parse($journal->date)->toDateString());
        $this->assertSame($this->branch->id, $journal->branch_id);
        $this->assertSame($loanId, (int) $journal->postable_id);
        $this->assertStringContainsString((string) Loan::query()->findOrFail($loanId)->loan_account_number, (string) $journal->description);
        $this->assertStringStartsWith('EXST-', (string) Loan::query()->findOrFail($loanId)->loan_account_number);
        $this->assertStringContainsString('registered existing loan', (string) $journal->description);
        $this->assertStringContainsString('released Jan 15, 2026', (string) $journal->description);

        $lines = AccountingJournalLine::query()->where('accounting_journal_id', $journal->id)->get();
        $receivable = AccountMap::resolve()->accountFor('loans_receivable');
        $this->assertSame(200000, (int) $lines->firstWhere('accounting_account_id', $receivable)->debit);
        $this->assertSame(200000, (int) $lines->firstWhere('accounting_account_id', $this->account(OpeningBalancePoster::OPENING_EQUITY_CODE))->credit);
        $this->assertCount(2, $lines);
    }

    public function test_a_later_collection_leaves_the_receivable_at_zero_not_negative(): void
    {
        $this->seedChartOfAccounts();
        $this->finaliseOpeningBalances('2026-06-30');

        // Ten periods paid on time and period 11 in advance on the as-of date:
        // ₱1,000.00 of principal is left, all of it on period 12.
        $payments = $this->onTimePayments(10);
        $payments[] = ['payment_date' => '2026-12-09', 'amount' => '1360.00', 'method' => 'cash'];
        $id = $this->draft(payments: $payments);
        $this->reconcile($id, ['principal' => '1000.00', 'interest' => '360.00', 'penalty' => '0.00', 'insurance' => '0.00'])->assertOk();
        $loanId = $this->confirm($id, body: ['in_opening_balances' => false])->assertCreated()->json('data.id');

        $this->travelTo(Carbon::parse('2027-01-15 09:00', 'Asia/Manila'));
        app(RepaymentService::class)->processRepayment(Loan::query()->findOrFail($loanId), 1360.0, '2027-01-15', $this->admin);

        $receivable = AccountMap::resolve()->accountFor('loans_receivable');
        $balance = (int) AccountingJournalLine::query()
            ->where('accounting_account_id', $receivable)
            ->whereIn('accounting_journal_id', AccountingJournal::query()->whereIn('source', ['existing_loan', 'loan_collection'])->select('id'))
            ->selectRaw('COALESCE(SUM(debit) - SUM(credit), 0) as balance')
            ->value('balance');

        $this->assertSame(0, $balance);
    }

    private function finaliseOpeningBalances(string $asOf): void
    {
        app(OpeningBalancePoster::class)->post(
            [
                ['account_id' => $this->account('1010'), 'debit' => 100000, 'credit' => 0],
                ['account_id' => $this->account(OpeningBalancePoster::OPENING_EQUITY_CODE), 'debit' => 0, 'credit' => 100000],
            ],
            $asOf,
            ['reference' => OpeningBalancePoster::REFERENCE],
            null,
            $this->admin->id,
        );
    }
}
