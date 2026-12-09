<?php

namespace Tests\Feature\ExistingLoans;

use App\Models\AmortizationSchedule;
use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\LoanProduct;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\BuildsExistingLoans;

/**
 * Contract tests 2 and 3: the filled-in maturity date and total interest are
 * the release engine's (POST /loans/preview for the same terms), and the
 * preview writes nothing.
 */
class ExistingLoanPreviewTest extends TestCase
{
    use BuildsExistingLoans;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpExistingLoans();
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function terms(): array
    {
        return [
            'monthly straight' => [['interest_method' => 'straight', 'frequency' => 'monthly', 'interest_rate_frequency' => 'monthly'], 'monthly', '2.5'],
            'monthly diminishing' => [['interest_method' => 'diminishing', 'frequency' => 'monthly', 'interest_rate_frequency' => 'monthly'], 'monthly', '2.75'],
            'weekly straight' => [['interest_method' => 'straight', 'frequency' => 'weekly', 'interest_rate_frequency' => 'weekly'], 'weekly', '0.6'],
        ];
    }

    /**
     * @param  array<string, mixed>  $productTerms
     */
    #[DataProvider('terms')]
    public function test_the_fill_ins_equal_the_loan_form_preview(array $productTerms, string $frequency, string $rate): void
    {
        $product = LoanProduct::factory()->create([
            ...$productTerms,
            'interest_rate' => 5,
            'min_interest_rate' => 0.1,
            'term' => 6,
            'max_term' => 12,
            'term_unit' => 'months',
        ]);

        $form = $this->postJson('/api/loans/preview', [
            'loan_product_id' => $product->id,
            'principal_amount' => 25000,
            'interest_rate' => $rate,
            'term' => 6,
            'frequency' => $frequency,
            'start_date' => '2026-03-31',
            'deductions' => [],
        ])->assertOk();

        $preview = $this->previewEntry([
            'loan_product_id' => $product->id,
            'principal_amount' => '25000.00',
            'interest_rate' => $rate,
            'payment_frequency' => $frequency,
            'term_in_months' => 6,
            'date_released' => '2026-03-31',
            'principal_balance' => '25000.00',
            'interest_balance' => '0.00',
            'processing_fee' => null,
        ])->assertOk();

        $this->assertSame($form->json('data.maturity_date'), $preview->json('data.maturity_date'));
        $this->assertTrue($preview->json('data.maturity_date_from_terms'));
        $this->assertSame(
            number_format((float) $form->json('data.amortization.totals.interest_due'), 2, '.', ''),
            $preview->json('data.interest_amount'),
        );
        $this->assertTrue($preview->json('data.interest_amount_from_terms'));
        $this->assertSame($product->interest_method, $preview->json('data.interest_method'));
    }

    public function test_the_preview_writes_nothing(): void
    {
        $loans = Loan::query()->count();
        $schedules = AmortizationSchedule::query()->count();
        $audits = AuditLog::query()->count();

        $this->previewEntry()->assertOk();

        $this->assertSame($loans, Loan::query()->count());
        $this->assertSame($schedules, AmortizationSchedule::query()->count());
        $this->assertSame($audits, AuditLog::query()->count());
    }

    public function test_the_preview_answers_the_contract_shape(): void
    {
        $data = $this->previewEntry()->assertOk()->json('data');

        $this->assertSame('straight', $data['interest_method']);
        $this->assertSame('Straight', $data['interest_method_label']);
        $this->assertSame('3', $data['interest_rate']);
        $this->assertSame('per month', $data['interest_rate_period_label']);
        $this->assertSame('monthly', $data['payment_frequency']);
        $this->assertSame(12, $data['periods']);
        $this->assertSame('2026-01-15', $data['date_released']);
        $this->assertSame('2027-01-15', $data['maturity_date']);
        $this->assertSame('3600.00', $data['interest_amount']);
        $this->assertSame('2026-12-09', $data['as_of_date']);
        $this->assertSame([
            'principal' => '10000.00',
            'interest' => '3600.00',
            'principal_paid' => '8333.30',
            'interest_paid' => '3300.00',
            'principal_balance' => '1666.70',
            'interest_balance' => '300.00',
            'total_outstanding' => '1966.70',
        ], $data['totals']);
        $this->assertSame([['name' => 'Processing Fee', 'amount' => '100.00']], $data['deductions']);
        $this->assertSame('100.00', $data['total_deductions']);
        $this->assertSame('9900.00', $data['net_proceeds']);
        $this->assertCount(12, $data['schedule']);
        $this->assertSame([
            'period_number' => 1,
            'due_date' => '2026-02-15',
            'principal_due' => '833.33',
            'interest_due' => '300.00',
            'principal_paid' => '833.33',
            'interest_paid' => '300.00',
            'status' => 'paid',
            'status_label' => 'Paid',
        ], $data['schedule'][0]);
        $this->assertSame(['partial', 'Partly paid'], [$data['schedule'][10]['status'], $data['schedule'][10]['status_label']]);
        $this->assertSame(['pending', 'Unpaid'], [$data['schedule'][11]['status'], $data['schedule'][11]['status_label']]);
        $this->assertSame([], $data['warnings']);
    }

    public function test_given_figures_are_kept_and_say_so(): void
    {
        $data = $this->previewEntry(['maturity_date' => '2027-01-15', 'interest_amount' => '3000.00'])->assertOk()->json('data');

        $this->assertFalse($data['maturity_date_from_terms']);
        $this->assertFalse($data['interest_amount_from_terms']);
        $this->assertSame('3000.00', $data['interest_amount']);
        $this->assertSame('250.00', $data['schedule'][0]['interest_due']);
    }

    public function test_a_weekly_rate_is_labelled_per_week_and_a_bounds_breach_warns_in_words(): void
    {
        $data = $this->previewEntry([
            'payment_frequency' => 'weekly',
            'interest_rate' => '0.5',
            'term_in_months' => 6,
            'principal_balance' => '10000.00',
            'interest_balance' => '0.00',
            'as_of_date' => '2026-01-15',
        ])->assertOk()->json('data');

        $this->assertSame('per week', $data['interest_rate_period_label']);

        // 0.5% a week is about 2.14% a month, below the product's 3%.
        $breach = collect($data['warnings'])->firstWhere('field', 'loan_product_id');
        $this->assertNotNull($breach);
        $this->assertStringContainsString('the interest rate is below its range', $breach['message']);
        $this->assertStringNotContainsString('rate_below_min', $breach['message']);

        // The engine's own maturity date for a weekly loan is never "off schedule".
        $this->assertNull(collect($data['warnings'])->firstWhere('field', 'maturity_date'));
    }
}
