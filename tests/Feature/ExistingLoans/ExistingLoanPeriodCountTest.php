<?php

namespace Tests\Feature\ExistingLoans;

use App\Models\LoanProduct;
use App\Services\CsvImport\CsvRatePeriod;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * Each other frequency: the frequency, then the days added to the engine's
     * maturity date for the mismatch, then the periods those days add.
     *
     * @return array<string, array{0: string, 1: int, 2: int}>
     */
    public static function otherFrequencies(): array
    {
        return [
            'daily' => ['daily', 5, 5],
            'every 2 weeks' => ['bi_weekly', 14, 1],
            'twice a month' => ['semi_monthly', 15, 1],
        ];
    }

    #[DataProvider('otherFrequencies')]
    public function test_each_frequency_takes_the_engine_interest_when_the_dates_match_and_is_refused_when_they_do_not(string $frequency, int $extraDays, int $extraPeriods): void
    {
        [$product, $engine] = $this->engineFor($frequency);
        $entry = $this->matchingEntry($product, $frequency, $engine);

        $data = $this->previewEntry($entry)->assertOk()->json('data');

        $periods = count($engine['amortization']['rows']);
        $this->assertSame($periods, $data['periods']);
        $this->assertSame($engine['maturity_date'], $data['maturity_date']);
        $this->assertTrue($data['interest_amount_from_terms']);
        $this->assertSame($this->pesos($engine['amortization']['totals']['interest_due']), $data['interest_amount']);

        $words = ['daily' => 'daily payments', 'bi_weekly' => 'payments every 2 weeks', 'semi_monthly' => 'twice-a-month payments'][$frequency];
        $later = Carbon::parse($engine['maturity_date'])->addDays($extraDays)->toDateString();

        $this->previewEntry([...$entry, 'maturity_date' => $later])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['maturity_date' => sprintf(
                'The maturity date gives %d %s, but a 3-month term gives %d. Correct the term or the maturity date, or type the Total Interest.',
                $periods + $extraPeriods,
                $words,
                $periods,
            )]);
    }

    public function test_upon_maturity_takes_the_engine_interest_when_the_dates_match_and_is_refused_when_they_do_not(): void
    {
        [$product, $engine] = $this->engineFor('upon_maturity');
        $entry = $this->matchingEntry($product, 'upon_maturity', $engine);

        $data = $this->previewEntry($entry)->assertOk()->json('data');

        $this->assertSame('2026-04-05', $engine['maturity_date']);
        $this->assertSame('2026-04-05', $data['maturity_date']);
        $this->assertTrue($data['interest_amount_from_terms']);
        $this->assertSame($this->pesos($engine['amortization']['totals']['interest_due']), $data['interest_amount']);

        $this->previewEntry([...$entry, 'maturity_date' => '2026-05-05'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['maturity_date' => 'The maturity date gives a 4-month term, but the term is 3 months. Correct the term or the maturity date, or type the Total Interest.']);
    }

    /**
     * A product paid `$frequency`, with its rate in the period the entry
     * stores it in, and the loan form's preview (the release engine) for a
     * 3-month term released 2026-01-05.
     *
     * @return array{0: LoanProduct, 1: array<string, mixed>}
     */
    private function engineFor(string $frequency): array
    {
        $product = LoanProduct::factory()->create([
            'interest_method' => 'straight',
            'frequency' => $frequency,
            'interest_rate_frequency' => CsvRatePeriod::forPaymentFrequency($frequency),
            'interest_rate' => 5,
            'min_interest_rate' => 0.1,
            'term' => 3,
            'max_term' => 12,
            'term_unit' => 'months',
        ]);

        $engine = $this->postJson('/api/loans/preview', [
            'loan_product_id' => $product->id,
            'principal_amount' => 10000,
            'interest_rate' => '0.5',
            'term' => 3,
            'frequency' => $frequency,
            'start_date' => '2026-01-05',
            'deductions' => [],
        ])->assertOk()->json('data');

        return [$product, $engine];
    }

    /**
     * The same loan typed in with the engine's maturity date and the interest
     * left blank, nothing paid yet.
     *
     * @param  array<string, mixed>  $engine
     * @return array<string, mixed>
     */
    private function matchingEntry(LoanProduct $product, string $frequency, array $engine): array
    {
        return [
            'loan_product_id' => $product->id,
            'principal_amount' => '10000.00',
            'interest_rate' => '0.5',
            'payment_frequency' => $frequency,
            'term_in_months' => 3,
            'date_released' => '2026-01-05',
            'maturity_date' => $engine['maturity_date'],
            'interest_amount' => null,
            'processing_fee' => null,
            'principal_balance' => '10000.00',
            'interest_balance' => $this->pesos($engine['amortization']['totals']['interest_due']),
        ];
    }

    private function pesos(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
