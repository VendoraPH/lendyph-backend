<?php

namespace Tests\Feature;

use App\Models\Loan;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * `insurance:two-premiums-report` (task 14zfbg0fydy, D6a): released loans
 * that took two insurance premiums before the single-premium guard, listed
 * for the accountant. It reads only, and never recalculates a loan.
 */
class ReportLoansWithTwoInsurancePremiumsTest extends TestCase
{
    use SetupLendyPH;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
    }

    public function test_it_lists_released_loans_with_two_premiums_and_only_reads(): void
    {
        // A Settings fee and the release dialog's premium, collected in full.
        $feeAndDialog = $this->loan('released', [$this->fee(750, 7), $this->typed(750)], ['insurance_premium_amount' => 750, 'insurance_payment_type' => 'full']);
        // One typed on the application, and a dialog premium paid ₱0.00 at release (all owed).
        $typedAndOwed = $this->loan('completed', [$this->typed(500)], ['insurance_premium_amount' => 600, 'insurance_payment_type' => 'partial', 'insurance_partial_amount' => 0, 'insurance_remaining_balance' => 600]);
        // One premium each: not listed.
        $dialogOnly = $this->loan('ongoing', [$this->typed(750)], ['insurance_premium_amount' => 750, 'insurance_payment_type' => 'full']);
        $feeOnly = $this->loan('released', [$this->fee(750, 7), ['name' => 'Processing Fee', 'amount' => 500, 'type' => 'fixed']]);
        // Not released: not listed.
        $draft = $this->loan('approved', [$this->fee(750, 7), $this->typed(750)]);

        $writes = [];
        DB::listen(function (QueryExecuted $query) use (&$writes): void {
            if (! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $writes[] = $query->sql;
            }
        });
        $before = Loan::query()->orderBy('id')->get()->map->getAttributes()->all();

        $exit = Artisan::call('insurance:two-premiums-report', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertSame([], $writes, 'The report wrote to the database.');
        $this->assertSame($before, Loan::query()->orderBy('id')->get()->map->getAttributes()->all());

        $this->assertStringContainsString('Read only. Nothing is written.', $output);
        $this->assertStringContainsString($feeAndDialog->displayNumber(), $output);
        $this->assertStringContainsString('₱750.00 (Fees settings, fee #7); ₱750.00 (release dialog)', $output);
        $this->assertStringContainsString($typedAndOwed->displayNumber(), $output);
        $this->assertStringContainsString('₱500.00 (application); ₱600.00 (release dialog)', $output);
        $this->assertStringContainsString('₱1,100.00', $output);
        $this->assertStringContainsString('Loans with two premiums or more: 2 loans, ₱2,600.00 in premiums', $output);

        foreach ([$dialogOnly, $feeOnly, $draft] as $loan) {
            $this->assertStringNotContainsString($loan->displayNumber(), $output);
        }
    }

    public function test_it_says_none_when_no_loan_took_two_premiums(): void
    {
        $this->loan('released', [$this->fee(750, 7)]);

        Artisan::call('insurance:two-premiums-report');
        $output = Artisan::output();

        $this->assertStringContainsString('None.', $output);
        $this->assertStringContainsString('Loans with two premiums or more: 0 loans, ₱0.00 in premiums', $output);
    }

    /**
     * @param  list<array<string, mixed>>  $deductions
     * @param  array<string, mixed>  $insurance
     */
    private function loan(string $status, array $deductions, array $insurance = []): Loan
    {
        return Loan::factory()->create([
            'branch_id' => $this->branch->id,
            'status' => $status,
            'released_at' => in_array($status, Loan::EVER_RELEASED_STATUSES, true) ? now()->subDay() : null,
            'deductions' => $deductions,
            ...$insurance,
        ]);
    }

    /** @return array<string, mixed> */
    private function fee(int $amount, int $feeId): array
    {
        return ['name' => 'Insurance Premium', 'amount' => $amount, 'type' => 'fixed', 'original_value' => $amount, 'fee_id' => $feeId];
    }

    /** @return array<string, mixed> */
    private function typed(int $amount): array
    {
        return ['name' => 'Insurance Premium', 'amount' => $amount, 'type' => 'fixed', 'original_value' => $amount];
    }
}
