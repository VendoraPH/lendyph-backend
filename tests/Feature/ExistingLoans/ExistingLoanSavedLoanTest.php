<?php

namespace Tests\Feature\ExistingLoans;

use App\Models\AccountingJournal;
use App\Models\AmortizationSchedule;
use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\LoanApprovalStep;
use App\Models\Repayment;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsExistingLoans;

/**
 * Contract tests 7 and 8: what the save writes (an Ongoing loan, its schedule
 * and one audit row, nothing else), and how the loan behaves afterwards
 * (Record Payment's as-of cutoff, the allocation engine, no penalty before the
 * as-of date).
 */
class ExistingLoanSavedLoanTest extends TestCase
{
    use BuildsExistingLoans;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpExistingLoans();
    }

    public function test_the_saved_loan_is_ongoing_with_nothing_else_written(): void
    {
        $journals = AccountingJournal::query()->count();
        $notifications = DB::table('notifications')->count();

        $response = $this->saveEntry()->assertCreated();

        $loan = Loan::query()->findOrFail($response->json('data.id'));
        $response->assertExactJson([
            'message' => 'Loan EXST-00001 added.',
            'data' => ['id' => $loan->id, 'display_number' => 'EXST-00001', 'loan_account_number' => 'EXST-00001'],
        ]);

        $this->assertSame('ongoing', $loan->status);
        $this->assertSame('MCC-0001', $loan->external_loan_no);
        $this->assertSame('EXST-00001', $loan->loan_account_number);
        $this->assertSame('2026-12-09', $loan->imported_arrears_baseline->toDateString());
        $this->assertSame('2026-01-15', $loan->released_at->toDateString());
        $this->assertNull($loan->released_by);
        $this->assertSame($this->admin->id, $loan->created_by);
        $this->assertSame($this->branch->id, $loan->branch_id);
        $this->assertSame(Loan::SCHEDULE_ROUNDING_EXACT, $loan->schedule_rounding);
        $this->assertSame('2027-01-15', $loan->maturity_date->toDateString());
        $this->assertSame('Store capital', $loan->purpose);
        $this->assertSame('9900.00', (string) $loan->net_proceeds);
        $this->assertSame(3, (int) $loan->grace_period_days);

        $this->assertSame(0, LoanApprovalStep::query()->where('loan_id', $loan->id)->count());
        $this->assertSame(0, Repayment::query()->where('loan_id', $loan->id)->count());
        $this->assertSame($journals, AccountingJournal::query()->count());
        $this->assertSame($notifications, DB::table('notifications')->count());
        $this->assertSame(12, AmortizationSchedule::query()->where('loan_id', $loan->id)->count());
    }

    public function test_its_summary_reads_the_balances_entered(): void
    {
        $id = $this->saveEntry()->assertCreated()->json('data.id');

        $summary = $this->getJson("/api/loans/{$id}/summary")->assertOk()->json('data');

        $this->assertEqualsWithDelta(1666.70, $summary['outstanding_principal'], 0.001);
        $this->assertEqualsWithDelta(300.00, $summary['outstanding_interest'], 0.001);
        $this->assertSame('2026-12-09', $summary['payments_counted_until']);

        $this->getJson("/api/loans/{$id}")->assertOk()->assertJsonPath('data.display_number', 'EXST-00001');
    }

    public function test_one_audit_row_in_words(): void
    {
        $before = AuditLog::query()->count();

        $id = $this->saveEntry()->assertCreated()->json('data.id');

        $this->assertSame($before + 1, AuditLog::query()->count());

        $row = AuditLog::query()->where('action', 'existing_loan_added')->sole();
        $this->assertSame(Loan::class, $row->auditable_type);
        $this->assertSame($id, $row->auditable_id);
        $this->assertSame($this->admin->id, $row->user_id);
        $this->assertSame(
            "Existing loan EXST-00001 (previous loan no. MCC-0001) added for {$this->member->full_name} ({$this->member->borrower_code}): Loan Amount ₱10,000.00, balances as of Dec 9, 2026: principal ₱1,666.70, interest ₱300.00",
            $row->description,
        );
    }

    /**
     * Released Jan 15, 2026 for 12 months; the record is up to Aug 31, 2026,
     * with periods 1 to 5 paid and periods 6 (Jul 15) and 7 (Aug 15) unpaid.
     * Today is Oct 20, 2026.
     */
    private function loanBehindItsAsOfDate(): Loan
    {
        $this->travelTo(now()->setDate(2026, 10, 20));

        $id = $this->saveEntry([
            'as_of_date' => '2026-08-31',
            'principal_balance' => '5833.35',
            'interest_balance' => '2100.00',
            'processing_fee' => null,
        ])->assertCreated()->json('data.id');

        return Loan::query()->findOrFail($id);
    }

    public function test_a_payment_on_or_before_the_as_of_date_is_refused(): void
    {
        $loan = $this->loanBehindItsAsOfDate();

        foreach (['2026-08-31', '2026-08-01'] as $day) {
            $this->postJson("/api/loans/{$loan->id}/repayments", ['amount_paid' => 1133.33, 'payment_date' => $day])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['payment_date' => "This loan's imported file already counts payments up to Aug 31, 2026. Record only payments made after that date."]);
        }

        $this->assertSame(0, Repayment::query()->where('loan_id', $loan->id)->count());
    }

    public function test_a_payment_after_the_as_of_date_is_allocated_by_the_engine(): void
    {
        $loan = $this->loanBehindItsAsOfDate();

        $this->postJson("/api/loans/{$loan->id}/repayments", ['amount_paid' => 1133.33, 'payment_date' => '2026-09-01'])
            ->assertCreated();

        $periods = $loan->amortizationSchedules()->reorder()->orderBy('period_number')->get()->keyBy('period_number');

        // Oldest unpaid first, interest then principal: period 6 is paid in
        // full, period 7 is untouched, and no penalty was taken.
        $this->assertSame('paid', $periods[6]->status);
        $this->assertSame('300.00', (string) $periods[6]->interest_paid);
        $this->assertSame('833.33', (string) $periods[6]->principal_paid);
        $this->assertSame('0.00', (string) $periods[7]->principal_paid);
        $this->assertSame('0.00', (string) $periods[7]->interest_paid);
        $this->assertSame('0.00', (string) $periods[6]->penalty_amount);
    }

    public function test_the_penalty_run_charges_nothing_before_the_as_of_date(): void
    {
        $loan = $this->loanBehindItsAsOfDate();

        Artisan::call('loans:apply-penalties');

        $periods = $loan->amortizationSchedules()->reorder()->orderBy('period_number')->get()->keyBy('period_number');

        // Periods 6 and 7 fell due before Aug 31: their penalties are inside
        // the balances entered.
        $this->assertSame('0.00', (string) $periods[6]->penalty_amount);
        $this->assertSame('0.00', (string) $periods[7]->penalty_amount);

        // Period 8 (Sep 15) fell due after it, so Lendy charges it.
        $this->assertGreaterThan(0, (float) $periods[8]->penalty_amount);
    }
}
