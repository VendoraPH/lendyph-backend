<?php

namespace Tests\Feature\ExistingLoans;

use App\Models\LoanProduct;
use Tests\TestCase;
use Tests\Traits\BuildsExistingLoans;

/**
 * A typed maturity date with the total interest left blank: the interest is
 * worked out for the term, so the dates must give the term's number of
 * periods, or the save is refused on the maturity date.
 */
class ExistingLoanPeriodCountTest extends TestCase
{
    use BuildsExistingLoans;

    private LoanProduct $weekly;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpExistingLoans();

        $this->weekly = LoanProduct::factory()->create([
            'interest_method' => 'straight',
            'frequency' => 'weekly',
            'interest_rate_frequency' => 'weekly',
            'interest_rate' => 0.5,
            'min_interest_rate' => 0.1,
            'term' => 6,
            'max_term' => 12,
            'term_unit' => 'months',
        ]);
    }

    /**
     * 2026-01-05 to 2026-04-06 is 13 weeks; a 6-month weekly term is 26.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function weeklyEntry(array $overrides = []): array
    {
        return [
            'loan_product_id' => $this->weekly->id,
            'principal_amount' => '10000.00',
            'interest_rate' => '0.5',
            'payment_frequency' => 'weekly',
            'term_in_months' => 6,
            'date_released' => '2026-01-05',
            'maturity_date' => '2026-04-06',
            'interest_amount' => null,
            'processing_fee' => null,
            'principal_balance' => '10000.00',
            'interest_balance' => '0.00',
            ...$overrides,
        ];
    }

    public function test_dates_that_disagree_with_the_term_are_refused_when_the_interest_is_blank(): void
    {
        $message = 'The maturity date gives 13 weekly payments, but a 6-month term gives 26. Correct the term or the maturity date, or type the Total Interest.';

        $this->previewEntry($this->weeklyEntry())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['maturity_date' => $message]);

        $this->saveEntry($this->weeklyEntry())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['maturity_date' => $message]);
    }

    public function test_the_same_dates_are_accepted_when_the_interest_is_typed(): void
    {
        $data = $this->previewEntry($this->weeklyEntry([
            'interest_amount' => '650.00',
            'interest_balance' => '650.00',
        ]))->assertOk()->json('data');

        $this->assertSame(13, $data['periods']);
        $this->assertSame('2026-04-06', $data['maturity_date']);
        $this->assertSame('650.00', $data['interest_amount']);
        $this->assertFalse($data['interest_amount_from_terms']);
    }

    public function test_a_monthly_maturity_that_matches_the_term_takes_the_engine_interest(): void
    {
        $fromTerms = $this->previewEntry()->assertOk()->json('data');

        $data = $this->previewEntry(['maturity_date' => '2027-01-15'])->assertOk()->json('data');

        $this->assertSame(12, $data['periods']);
        $this->assertFalse($data['maturity_date_from_terms']);
        $this->assertTrue($data['interest_amount_from_terms']);
        $this->assertSame($fromTerms['interest_amount'], $data['interest_amount']);
        $this->assertSame('3600.00', $data['interest_amount']);
    }

    public function test_a_monthly_maturity_a_month_off_the_term_is_refused_when_the_interest_is_blank(): void
    {
        $this->previewEntry(['maturity_date' => '2027-02-15'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['maturity_date' => 'The maturity date gives 13 monthly payments, but a 12-month term gives 12. Correct the term or the maturity date, or type the Total Interest.']);
    }
}
