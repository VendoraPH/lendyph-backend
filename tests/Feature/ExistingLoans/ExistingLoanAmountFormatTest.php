<?php

namespace Tests\Feature\ExistingLoans;

use App\Http\Requests\Loan\ExistingLoanRequest;
use App\Models\Loan;
use App\Services\ExistingLoans\ExistingLoanEntry;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\BuildsExistingLoans;

/**
 * An amount Money::toCentavos() can't read is refused on its own field, in
 * words, and is never saved as ₱0.00 or dropped.
 */
class ExistingLoanAmountFormatTest extends TestCase
{
    use BuildsExistingLoans;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpExistingLoans();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unreadableAmounts(): array
    {
        $cases = [];

        foreach (array_keys(ExistingLoanRequest::MONEY_FIELDS) as $field) {
            foreach (['.75', '12500.', '+500', '1e3'] as $value) {
                $cases["{$field} {$value}"] = [$field, $value];
            }
        }

        return $cases;
    }

    #[DataProvider('unreadableAmounts')]
    public function test_an_amount_not_in_figures_is_refused_on_its_field(string $field, string $value): void
    {
        $loans = Loan::query()->count();
        $message = sprintf(ExistingLoanRequest::AMOUNT_IN_FIGURES, ExistingLoanRequest::MONEY_FIELDS[$field]);

        $this->previewEntry([$field => $value, 'other_fee_detail' => 'Notarial'])
            ->assertStatus(422)
            ->assertJsonValidationErrors([$field => $message]);

        $this->saveEntry([$field => $value, 'other_fee_detail' => 'Notarial'])
            ->assertStatus(422)
            ->assertJsonValidationErrors([$field => $message]);

        $this->assertSame($loans, Loan::query()->count());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unreadableRates(): array
    {
        return ['.5' => ['.5'], '3.' => ['3.'], '+3' => ['+3'], '3e0' => ['3e0']];
    }

    #[DataProvider('unreadableRates')]
    public function test_a_rate_not_in_figures_is_refused(string $rate): void
    {
        $this->previewEntry(['interest_rate' => $rate])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['interest_rate' => 'Enter the interest rate in figures, like 3 or 2.5.']);
    }

    public function test_amounts_in_figures_are_read_exactly(): void
    {
        $data = $this->previewEntry([
            'principal_amount' => '12500.5',
            'interest_amount' => '12500',
            'principal_balance' => '12500.5',
            'interest_balance' => '12500',
            'processing_fee' => '0.50',
        ])->assertOk()->json('data');

        $this->assertSame('12500.50', $data['totals']['principal']);
        $this->assertSame('12500.00', $data['totals']['interest']);
        $this->assertSame('12500.50', $data['totals']['principal_balance']);
        $this->assertSame('12500.00', $data['totals']['interest_balance']);
        $this->assertSame([['name' => 'Processing Fee', 'amount' => '0.50']], $data['deductions']);
    }

    public function test_json_numbers_still_work(): void
    {
        $data = $this->previewEntry([
            'principal_amount' => 10000,
            'interest_rate' => 3,
            'principal_balance' => 1666.7,
            'interest_balance' => 300,
            'processing_fee' => 100.5,
            'service_fee' => 25,
        ])->assertOk()->json('data');

        $this->assertSame('10000.00', $data['totals']['principal']);
        $this->assertSame('3600.00', $data['totals']['interest']);
        $this->assertSame('1666.70', $data['totals']['principal_balance']);
        $this->assertSame('300.00', $data['totals']['interest_balance']);
        $this->assertSame([
            ['name' => 'Processing Fee', 'amount' => '100.50'],
            ['name' => 'Service Fee', 'amount' => '25.00'],
        ], $data['deductions']);

        $this->saveEntry([
            'principal_amount' => 10000,
            'principal_balance' => 1666.7,
            'interest_balance' => 300,
            'processing_fee' => 100.5,
        ])->assertCreated();

        $loan = Loan::query()->where('external_loan_no', 'MCC-0001')->sole();
        $this->assertSame('10000.00', (string) $loan->principal_amount);
        $this->assertSame(['Processing Fee'], array_column($loan->deductions, 'name'));
        $this->assertEquals(100.5, $loan->deductions[0]['amount']);
    }

    /**
     * Behind the request's format rule: an amount that still reaches the
     * service unreadable is refused on its field, never read as ₱0.00.
     */
    public function test_the_service_refuses_an_unreadable_amount_itself(): void
    {
        $entry = $this->app->make(ExistingLoanEntry::class);

        foreach (array_keys(ExistingLoanRequest::MONEY_FIELDS) as $field) {
            foreach (['.75', '12500.', '+500'] as $value) {
                try {
                    $entry->preview($this->entry([$field => $value, 'other_fee_detail' => 'Notarial']), $this->admin);
                    $this->fail("{$field} {$value} was not refused.");
                } catch (ValidationException $e) {
                    $this->assertSame(
                        [$field => [sprintf(ExistingLoanRequest::AMOUNT_IN_FIGURES, ExistingLoanRequest::MONEY_FIELDS[$field])]],
                        $e->errors(),
                        "{$field} {$value}",
                    );
                }
            }
        }
    }
}
