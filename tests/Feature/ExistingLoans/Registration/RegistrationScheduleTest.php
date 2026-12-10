<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\ExistingLoanRegistration;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * Plan §7.1, schedule tests 1–3: the schedule comes from the release engine on
 * the historical release date; adjusted rows keep the original; a changed term
 * regenerates and says which payments are re-allocated.
 */
class RegistrationScheduleTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_it_builds_the_schedule_from_the_historical_release_date_with_the_release_engine(): void
    {
        $id = $this->draft();

        $engine = $this->postJson('/api/loans/preview', [
            'loan_product_id' => $this->product->id,
            'principal_amount' => 12000,
            'interest_rate' => 3,
            'term' => 12,
            'frequency' => 'monthly',
            'start_date' => '2026-01-15',
        ])->assertOk()->json('data.amortization.rows');

        $original = $this->preview($id)->assertOk()->json('data.schedule.original');

        $this->assertCount(12, $original);
        $this->assertCount(count($engine), $original);

        foreach ($engine as $i => $row) {
            $this->assertSame($row['due_date'], $original[$i]['due_date']);
            $this->assertSame(number_format((float) $row['principal_due'], 2, '.', ''), $original[$i]['principal_due']);
            $this->assertSame(number_format((float) $row['interest_due'], 2, '.', ''), $original[$i]['interest_due']);
        }

        $this->assertSame('2026-02-15', $original[0]['due_date']);
        $this->assertSame('1000.00', $original[0]['principal_due']);
        $this->assertSame('360.00', $original[0]['interest_due']);
        $this->assertNull($this->preview($id)->json('data.schedule.adjusted'));
    }

    public function test_it_keeps_the_original_schedule_when_rows_are_adjusted_and_refuses_a_principal_column_that_does_not_add_up(): void
    {
        $id = $this->draft();
        $rows = $this->preview($id)->json('data.schedule.original');
        $rows = array_map(fn (array $row): array => [
            'period_number' => $row['period_number'],
            'due_date' => $row['due_date'],
            'principal_due' => $row['principal_due'],
            'interest_due' => $row['interest_due'],
        ], $rows);

        // Move the first due date and charge less interest on it: accepted.
        $rows[0]['due_date'] = '2026-02-20';
        $rows[0]['interest_due'] = '300.00';
        $this->step($id, 'schedule', ['rows' => $rows])->assertOk();

        $preview = $this->preview($id)->assertOk();
        $this->assertSame('2026-02-15', $preview->json('data.schedule.original.0.due_date'));
        $this->assertSame('360.00', $preview->json('data.schedule.original.0.interest_due'));
        $this->assertSame('2026-02-20', $preview->json('data.schedule.adjusted.0.due_date'));
        $this->assertSame('300.00', $preview->json('data.schedule.adjusted.0.interest_due'));
        $this->assertSame('4260.00', $preview->json('data.schedule.totals.interest_due'));

        // A principal column that no longer adds up to the loan amount.
        $rows[1]['principal_due'] = '900.00';
        $this->step($id, 'schedule', ['rows' => $rows])
            ->assertUnprocessable()
            ->assertJsonPath('errors.rows.0', 'The principal column adds up to ₱11,900.00, but the loan amount is ₱12,000.00.');

        // Due dates out of order.
        $rows[1]['principal_due'] = '1000.00';
        $rows[1]['due_date'] = '2026-02-10';
        $this->step($id, 'schedule', ['rows' => $rows])->assertUnprocessable()->assertJsonValidationErrors('rows.1.due_date');

        // A period added.
        $extra = $rows;
        $extra[] = ['period_number' => 13, 'due_date' => '2027-02-15', 'principal_due' => '0.00', 'interest_due' => '0.00'];
        $this->step($id, 'schedule', ['rows' => $extra])->assertUnprocessable()->assertJsonValidationErrors('rows');
    }

    public function test_it_regenerates_on_a_changed_term_and_says_which_payments_are_reallocated_never_editing_them(): void
    {
        $id = $this->draft();
        $rows = array_map(fn (array $row): array => [
            'period_number' => $row['period_number'],
            'due_date' => $row['due_date'],
            'principal_due' => $row['principal_due'],
            'interest_due' => $row['interest_due'],
        ], $this->preview($id)->json('data.schedule.original'));
        $this->step($id, 'schedule', ['rows' => $rows])->assertOk();

        $response = $this->step($id, 'details', $this->details(['term' => 10, 'principal_amount' => '10000.00']))->assertOk();

        $response->assertJsonPath('notices.0.code', 'schedule_changed');
        $response->assertJsonPath('notices.0.payments_reallocated', 10);
        $response->assertJsonPath('notices.0.adjusted_rows_discarded', true);

        $registration = ExistingLoanRegistration::query()->findOrFail($id);
        $this->assertNull($registration->payload['schedule'] ?? null);
        $this->assertCount(10, $registration->payload['payments']['payments']);
        $this->assertSame('1360.00', $registration->payload['payments']['payments'][0]['amount']);

        $preview = $this->preview($id)->assertOk();
        $this->assertCount(10, $preview->json('data.schedule.original'));
        $this->assertSame('1000.00', $preview->json('data.schedule.original.0.principal_due'));
        $this->assertSame('300.00', $preview->json('data.schedule.original.0.interest_due'));
    }
}
