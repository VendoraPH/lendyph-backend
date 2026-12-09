<?php

namespace Tests\Feature\ExistingLoans\Integration;

use App\Models\AmortizationSchedule;
use App\Models\Loan;
use App\Services\LoanLedgerService;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;
use Tests\Traits\BuildsRegisteredLoanHistory;

/**
 * Plan §6.1: Lendy's own activity on a registered existing loan, after its
 * history. Whatever happens next, the Ledger's closing, the Statement of
 * Account's Debit less Credit and the summary's `total_outstanding` agree,
 * and no line is needed to reach the schedule.
 */
class RegisteredLoanActivityTest extends TestCase
{
    use BuildsRegisteredLoanHistory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_a_later_void(): void
    {
        $loan = $this->registeredWithHistory();
        $this->travelTo(now()->setDate(2026, 12, 12));
        $repayment = $this->postJson("/api/loans/{$loan->id}/repayments", ['payment_date' => '2026-12-12', 'amount_paid' => 1500, 'method' => 'cash'])
            ->assertCreated()->json('data.id');
        $this->assertBalanced($loan);

        $this->patchJson("/api/repayments/{$repayment}/void", ['void_reason' => 'Keyed in error'])->assertOk();

        $ledger = $this->assertBalanced($loan);
        $this->assertSame(array_sum(self::OPENING) - self::OPENING['insurance'], $this->closingOf($ledger));
    }

    public function test_a_penalty_waiver(): void
    {
        $loan = $this->registeredWithHistory();

        $this->applyAdjustment($loan, 'penalty_waiver', ['waive_all' => true]);

        $ledger = $this->assertBalanced($loan);
        $this->assertSame(0, $this->centavos($ledger['closing']['penalty']));
    }

    public function test_a_balance_adjustment(): void
    {
        $loan = $this->registeredWithHistory();

        $this->applyAdjustment($loan, 'balance_adjustment', ['target_principal_balance' => 8500]);

        $ledger = $this->assertBalanced($loan);
        $this->assertSame(850000, $this->centavos($ledger['closing']['principal']));
    }

    public function test_a_penalty_lendy_charged_shows_on_its_own_period(): void
    {
        $loan = $this->registeredWithHistory();

        // Periods 11 (Dec 15) and 12 (Jan 15) fall late under Lendy; periods
        // 4 to 10 were due before the as-of date and are never charged.
        $this->travelTo(now()->setDate(2027, 1, 25));
        $this->artisan('loans:apply-penalties')->assertSuccessful();

        $ledger = $this->assertBalanced($loan);
        $charged = AmortizationSchedule::query()->where('loan_id', $loan->id)->where('period_number', '>=', 11)
            ->orderBy('period_number')->get()
            ->mapWithKeys(fn (AmortizationSchedule $s): array => [(int) $s->period_number => $this->centavos($s->penalty_amount)])
            ->filter()
            ->all();
        $this->assertNotSame([], $charged);

        $lines = [];
        foreach ($ledger['rows'] as $row) {
            if ($row['kind'] === 'penalty_charge' && preg_match('/^Late penalty, period (\d+)/', $row['description'], $m) === 1) {
                $lines[(int) $m[1]] = ($lines[(int) $m[1]] ?? 0) + $this->centavos($row['penalty']);
            }
        }

        $this->assertSame($charged, $lines, 'Lendy\'s penalty lines are exactly what it charged, on the periods it charged.');

        // The history and the reconciliation keep their own lines.
        $this->assertContains('Recorded at registration: late penalty, period 2', array_column($ledger['rows'], 'description'));
        $this->assertSame(1, collect($ledger['rows'])->where('kind', 'reconciliation_adjustment')->where('penalty', '30.00')->count());
    }

    public function test_a_term_extension_and_a_restructure_in_place(): void
    {
        $loan = $this->registered();

        $this->applyAdjustment($loan, 'term_extension', ['additional_terms' => 2]);
        $this->assertBalanced($loan);

        $this->applyAdjustment($loan, 'restructure', ['term' => 16]);
        $ledger = $this->assertBalanced($loan);

        $this->assertSame(1200000, $this->centavos($ledger['rows'][0]['principal']));
        $this->assertSame(432000, $this->centavos($ledger['rows'][0]['interest']), 'The release keeps the interest the loan was registered with.');
    }

    public function test_step_4_adjusted_interest_is_the_releases_interest_even_after_a_rebuild(): void
    {
        $id = $this->draft();
        $rows = array_map(fn (array $row): array => [
            'period_number' => $row['period_number'],
            'due_date' => $row['due_date'],
            'principal_due' => $row['principal_due'],
            'interest_due' => $row['interest_due'],
        ], $this->preview($id)->json('data.schedule.original'));
        $rows[11]['interest_due'] = '300.00';
        $this->step($id, 'schedule', ['rows' => $rows])->assertOk();
        $this->reconcile($id, ['principal' => '2000.00', 'interest' => '660.00', 'penalty' => '0.00', 'insurance' => '0.00'])->assertOk();
        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        $ledger = $this->assertBalanced($loan);
        $this->assertSame(426000, $this->centavos($ledger['rows'][0]['interest']));

        $this->applyAdjustment($loan, 'term_extension', ['additional_terms' => 1]);

        $ledger = $this->assertBalanced($loan);
        $this->assertSame(426000, $this->centavos($ledger['rows'][0]['interest']), 'Never rebuilt by the engine, which would say ₱4,320.00.');
    }

    /**
     * Ledger closing = Statement Debit − Credit = `total_outstanding` (the
     * Ledger leaves the premium owed out), with no restated line.
     *
     * @return array<string, mixed> the Ledger
     */
    private function assertBalanced(Loan $loan): array
    {
        $ledger = $this->getJson("/api/loans/{$loan->id}/ledger")->assertOk()->json('data');
        $summary = $this->getJson("/api/loans/{$loan->id}/summary")->assertOk()->json('data');
        $statement = $this->getJson("/api/reports/statement-of-account/{$loan->id}")->assertOk()->json('data');

        $this->assertNotContains(LoanLedgerService::RESTATED, array_column($ledger['rows'], 'description'));

        foreach (['principal', 'interest', 'penalty'] as $column) {
            $this->assertSame($this->centavos($summary["outstanding_{$column}"]), $this->centavos($ledger['closing'][$column]), "closing.{$column}");
        }

        $outstanding = $this->centavos($summary['total_outstanding']);
        $this->assertSame($outstanding, $this->closingOf($ledger) + $this->centavos($summary['insurance_owed'] ?? 0));
        $this->assertSame(
            $outstanding,
            $this->centavos($statement['transaction_totals']['debit']) - $this->centavos($statement['transaction_totals']['credit']),
        );

        return $ledger;
    }

    /** @param  array<string, mixed>  $ledger */
    private function closingOf(array $ledger): int
    {
        return $this->centavos($ledger['closing']['principal']) + $this->centavos($ledger['closing']['interest']) + $this->centavos($ledger['closing']['penalty']);
    }

    /** @param  array<string, mixed>  $newValues */
    private function applyAdjustment(Loan $loan, string $type, array $newValues): void
    {
        $id = $this->postJson("/api/loans/{$loan->id}/adjustments", [
            'adjustment_type' => $type,
            'new_values' => $newValues,
        ])->assertCreated()->json('data.id');

        $this->patchJson("/api/loan-adjustments/{$id}/approve")->assertOk();
        $this->patchJson("/api/loan-adjustments/{$id}/apply")->assertOk();
    }
}
