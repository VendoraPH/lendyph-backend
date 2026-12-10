<?php

namespace Tests\Feature\ExistingLoans\Integration;

use App\Models\AmortizationSchedule;
use App\Models\Loan;
use App\Models\Repayment;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * The Wave 2 integration's two changes: a registered loan's amortization
 * preview falls on its registered due day, and a payment dated on or before
 * its as-of date is refused in a registered loan's own words. Every other
 * loan previews and refuses exactly as before.
 */
class RegisteredLoanPreviewAndCutoffTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    /** Released Jan 10, first paid Feb 28: due on the 28th, ten periods paid. */
    private function registeredOnThe28th(): Loan
    {
        $payments = [];

        foreach (['2026-02-28', '2026-03-28', '2026-04-28', '2026-05-28', '2026-06-28', '2026-07-28', '2026-08-28', '2026-09-28', '2026-10-28', '2026-11-28'] as $i => $date) {
            $payments[] = ['payment_date' => $date, 'amount' => '1360.00', 'method' => 'cash', 'reference_number' => 'OR-'.(3001 + $i)];
        }

        $id = $this->draft(['date_released' => '2026-01-10', 'first_payment_date' => '2026-02-28'], $payments);
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        return Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));
    }

    /** @return list<string> */
    private function previewDueDates(Loan $loan): array
    {
        return array_column($this->getJson("/api/loans/{$loan->id}/amortization-preview")->assertOk()->json('data'), 'due_date');
    }

    public function test_a_registered_loans_amortization_preview_falls_on_its_registered_due_day(): void
    {
        $loan = $this->registeredOnThe28th();

        $stored = AmortizationSchedule::query()->where('loan_id', $loan->id)->orderBy('period_number')
            ->pluck('due_date')->map(fn ($date): string => $date->toDateString())->all();

        $dates = $this->previewDueDates($loan);

        $this->assertCount(12, $dates);
        $this->assertSame(['2026-02-28', '2026-03-28', '2026-04-28'], array_slice($dates, 0, 3));
        $this->assertSame('2027-01-28', $dates[11]);
        $this->assertSame($stored, $dates);
    }

    public function test_every_other_loan_still_previews_on_its_start_day(): void
    {
        $native = $this->createReleasedLoan(['start_date' => '2026-03-10']);
        $this->assertNull($native->fresh()->schedule_anchor_day);

        $this->assertSame(
            ['2026-04-10', '2026-05-10', '2026-06-10', '2026-07-10', '2026-08-10', '2026-09-10'],
            $this->previewDueDates($native),
        );
    }

    public function test_a_payment_on_or_before_a_registered_loans_as_of_date_is_refused_in_its_own_words(): void
    {
        $loan = $this->registered();

        foreach (['2026-12-09', '2026-11-30'] as $day) {
            $this->postJson("/api/loans/{$loan->id}/repayments", ['amount_paid' => 1360, 'payment_date' => $day])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['payment_date' => 'This loan was registered with its payments up to Dec 9, 2026. Record only payments made after that date.']);

            $this->postJson("/api/loans/{$loan->id}/repayments/preview", ['amount_paid' => 1360, 'payment_date' => $day])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['payment_date' => 'This loan was registered with its payments up to Dec 9, 2026. Record only payments made after that date.']);
        }

        $this->assertSame(0, Repayment::query()->where('loan_id', $loan->id)->count());
    }
}
