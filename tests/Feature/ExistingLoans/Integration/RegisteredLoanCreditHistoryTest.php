<?php

namespace Tests\Feature\ExistingLoans\Integration;

use App\Models\Loan;
use App\Services\CreditScoring\MemberCreditData;
use App\Services\CreditScoring\PaymentHistory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsRegisteredLoanHistory;

/**
 * Plan §6.2 and §7.1 test 21: credit scoring counts a registered existing
 * loan's periods before its as-of date, dated by its past payments'
 * allocations, so late and missed periods count as late. A period paid only
 * through a reconciliation adjustment is legacy (its date is unknown). A
 * CSV-imported loan's periods before its as-of date stay left out.
 */
class RegisteredLoanCreditHistoryTest extends TestCase
{
    use BuildsRegisteredLoanHistory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_it_counts_the_periods_before_the_as_of_date_dated_by_the_past_payments(): void
    {
        $loan = $this->registeredWithHistory();

        $outcomes = $this->outcomesOf($loan);

        // Periods 1 to 10 fell due before Dec 9; 11 and 12 are not due yet.
        $this->assertSame(
            ['2026-02-15', '2026-03-15', '2026-04-15', '2026-05-15', '2026-06-15', '2026-07-15', '2026-08-15', '2026-09-15', '2026-10-15', '2026-11-15'],
            array_column($outcomes, 'due_date'),
        );

        // Paid on its day; paid 26 and 35 days late; then seven never paid.
        $this->assertSame([true, false, false, false, false, false, false, false, false, false], array_column($outcomes, 'on_time'));
        $this->assertSame([0, 26, 35], array_slice(array_column($outcomes, 'days_late'), 0, 3));
        $this->assertSame((int) Carbon::parse('2026-05-15')->diffInDays(Carbon::parse('2026-12-09')), $outcomes[3]['days_late']);
        $this->assertSame(array_fill(0, 10, false), array_column($outcomes, 'legacy'), 'Past payments carry their dates: none is legacy.');

        $history = PaymentHistory::from(MemberCreditData::load($this->member->id));
        $this->assertSame(10, $history->maturedCount);
        $this->assertSame(1, $history->onTimeCount);
        $this->assertSame(9, $history->lateCount);
        $this->assertSame(0, $history->legacyCount);
    }

    public function test_a_period_paid_only_through_a_reconciliation_adjustment_is_legacy(): void
    {
        // Three monthly periods from Aug 15, all due before Dec 9. Period 3
        // gets ₱1,000.00 of its ₱1,360.00; the record closes the rest.
        $id = $this->draft(
            details: ['principal_amount' => '3000.00', 'term' => 3, 'date_released' => '2026-08-15', 'external_loan_no' => 'OLD-0003'],
            payments: [
                ['payment_date' => '2026-09-15', 'amount' => '1090.00', 'method' => 'cash'],
                ['payment_date' => '2026-10-15', 'amount' => '1090.00', 'method' => 'cash'],
                ['payment_date' => '2026-11-15', 'amount' => '800.00', 'method' => 'cash'],
            ],
        );
        $this->adjust($id, 'penalty', '15.00');
        $preview = $this->preview($id)->json('data.figures');
        $this->reconcile($id, [
            'principal' => $preview['outstanding_principal'],
            'interest' => $preview['outstanding_interest'],
            'penalty' => '15.00',
            'insurance' => '0.00',
        ])->assertOk();
        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        // A reduction of the principal owed, as a documented principal
        // adjustment lays it on period 3: the period reads paid, its
        // principal due cut to what was paid.
        $period = DB::table('amortization_schedules')->where('loan_id', $loan->id)->where('period_number', 3)->first();
        DB::table('amortization_schedules')->where('id', $period->id)->update([
            'principal_due' => $period->principal_paid,
            'total_due' => (float) $period->principal_paid + (float) $period->interest_due,
        ]);

        $outcomes = $this->outcomesOf($loan);

        $this->assertCount(3, $outcomes);
        $this->assertSame([true, true, null], array_column($outcomes, 'on_time'));
        $this->assertSame([false, false, true], array_column($outcomes, 'legacy'));
        $this->assertNull($outcomes[2]['days_late']);

        $history = PaymentHistory::from(MemberCreditData::load($this->member->id));
        $this->assertSame(1, $history->legacyCount);
        $this->assertSame(2, $history->knownCount, 'Left out of the on-time measures.');
    }

    public function test_a_csv_imported_loans_periods_before_its_as_of_date_stay_left_out(): void
    {
        $loan = Loan::query()->findOrFail($this->saveEntry()->assertCreated()->json('data.id'));

        $this->assertSame([], $this->outcomesOf($loan));
    }

    /** @return list<array<string, mixed>> */
    private function outcomesOf(Loan $loan): array
    {
        $history = PaymentHistory::from(MemberCreditData::load((int) $loan->borrower_id));

        return array_values(array_filter($history->outcomes, fn (array $o): bool => $o['loan_id'] === $loan->id));
    }
}
