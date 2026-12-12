<?php

namespace Tests\Feature\ExistingLoans;

use App\Models\Borrower;
use App\Models\Branch;
use App\Models\BranchClosure;
use App\Models\Loan;
use App\Services\Branches\BranchWriteGuard;
use App\Services\ExistingLoans\ExistingLoanEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\BuildsExistingLoans;

/**
 * Contract test 4: every refusal is a 422 in words, on the field it concerns.
 */
class ExistingLoanValidationTest extends TestCase
{
    use BuildsExistingLoans;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpExistingLoans();
    }

    public function test_missing_fields_are_refused_in_words(): void
    {
        $response = $this->postJson('/api/existing-loans/preview', [])->assertStatus(422);

        foreach ([
            'borrower_id' => 'Choose the member the loan belongs to.',
            'loan_product_id' => 'Choose the loan product.',
            'principal_amount' => 'Enter the loan amount.',
            'interest_rate' => 'Enter the interest rate.',
            'payment_frequency' => 'Choose the payment frequency.',
            'term_in_months' => 'Enter the term in months.',
            'date_released' => 'Enter the date the loan was released.',
            'as_of_date' => 'Enter the date your record\'s balances are as of.',
            'principal_balance' => 'Enter the principal balance as of that date.',
            'interest_balance' => 'Enter the interest balance as of that date.',
        ] as $field => $message) {
            $this->assertSame([$message], $response->json("errors.{$field}"), $field);
        }

        // The previous loan no. is optional (CRM task LLMP-1, D5).
        $this->assertNull($response->json('errors.external_loan_no'));
    }

    public function test_a_fully_paid_loan_is_refused(): void
    {
        $this->previewEntry(['principal_balance' => '0', 'interest_balance' => '0.00'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['principal_balance' => ExistingLoanEntry::FULLY_PAID]);
    }

    public function test_balances_above_the_amounts_are_refused(): void
    {
        $this->previewEntry(['principal_balance' => '10000.01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['principal_balance' => 'The principal balance can\'t be more than the loan amount.']);

        $this->previewEntry(['interest_balance' => '3600.01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['interest_balance' => 'The interest balance (₱3,600.01) can\'t be more than the total interest (₱3,600.00).']);

        $this->previewEntry(['interest_amount' => '200.00', 'interest_balance' => '300.00'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['interest_balance' => 'The interest balance (₱300.00) can\'t be more than the total interest (₱200.00).']);
    }

    public function test_the_as_of_date_must_fall_between_the_release_and_today(): void
    {
        $this->previewEntry(['as_of_date' => '2026-01-14'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['as_of_date' => 'The balances-as-of date can\'t be before the date released.']);

        $this->previewEntry(['as_of_date' => '2026-12-10'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['as_of_date' => 'The balances-as-of date can\'t be after today.']);

        $this->previewEntry(['date_released' => '2026-12-10', 'as_of_date' => '2026-12-10'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_released' => 'The date released can\'t be after today.']);

        $this->previewEntry(['as_of_date' => '20261209'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['as_of_date' => 'The balances-as-of date must be a date written as year-month-day, such as 2026-11-24.']);

        $this->previewEntry(['maturity_date' => '2026-01-15'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['maturity_date' => 'The maturity date must be after the date released.']);
    }

    public function test_fees_above_the_principal_are_refused(): void
    {
        $this->previewEntry(['processing_fee' => '6000.00', 'service_fee' => '4000.01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['processing_fee' => 'The fees deducted at release (₱10,000.01) are more than the loan amount (₱10,000.00). Check the Processing Fee, Service Fee and Other Fee.']);
    }

    public function test_an_other_fee_needs_its_description(): void
    {
        $this->previewEntry(['other_fee_amount' => '50.00'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['other_fee_detail' => 'Describe the other fee. The disclosure statement lists every fee deducted at release.']);

        $this->previewEntry(['other_fee_amount' => '50.00', 'other_fee_detail' => 'Notarial'])
            ->assertOk()
            ->assertJsonPath('data.deductions.1', ['name' => 'Notarial', 'amount' => '50.00']);
    }

    public function test_money_rate_and_term_limits_are_in_words(): void
    {
        $this->previewEntry(['principal_amount' => '10000.005'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['principal_amount' => 'The loan amount can have at most two decimals (centavos).']);

        $this->previewEntry(['principal_amount' => '0'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['principal_amount' => 'The loan amount must be more than ₱0.00.']);

        $this->previewEntry(['interest_rate' => '3.12345'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['interest_rate' => 'The interest rate can have at most four decimals.']);

        $this->previewEntry(['interest_rate' => '100.5'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['interest_rate' => 'The interest rate can be at most 100%.']);

        $this->previewEntry(['term_in_months' => 121])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['term_in_months' => 'The term can be at most 120 months.']);

        $this->previewEntry(['external_loan_no' => str_repeat('9', 51)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['external_loan_no']);
    }

    public function test_a_rate_with_four_decimals_is_kept_as_sent(): void
    {
        $this->previewEntry(['interest_rate' => '2.8750', 'interest_amount' => '3450.00'])
            ->assertOk()
            ->assertJsonPath('data.interest_rate', '2.8750');

        $id = $this->saveEntry(['interest_rate' => '2.8750', 'interest_amount' => '3450.00'])->assertCreated()->json('data.id');
        $this->assertSame('2.8750', (string) Loan::query()->findOrFail($id)->getRawOriginal('interest_rate'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedMembers(): array
    {
        return [
            'inactive' => [['status' => 'inactive'], 'is inactive, so no loan can be added for them.'],
            'blacklisted' => [['status' => 'blacklisted'], 'is blacklisted, so no loan can be added for them.'],
            'pending' => [['status' => 'pending'], 'is still waiting for their registration to be approved, so no loan can be added for them yet.'],
            'withdrawn' => [['status' => 'withdrawn', 'membership_ended_on' => '2026-11-30'], 'has withdrawn: their membership ended on Nov 30, 2026, so no loan can be made, changed or released for them.'],
            'deceased' => [['status' => 'deceased', 'membership_ended_on' => '2026-11-30'], 'is recorded as deceased'],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    #[DataProvider('refusedMembers')]
    public function test_a_member_who_cannot_take_a_loan_is_refused(array $state, string $message): void
    {
        $member = Borrower::factory()->create(['branch_id' => $this->branch->id, ...$state]);

        $response = $this->saveEntry(['borrower_id' => $member->id])->assertStatus(422);

        $this->assertStringContainsString($message, $response->json('errors.borrower_id.0'));
        $this->assertStringContainsString($member->borrower_code, $response->json('errors.borrower_id.0'));
        $this->assertFalse(Loan::query()->where('external_loan_no', 'MCC-0001')->exists());
    }

    public function test_a_closed_or_closing_branch_takes_no_existing_loan(): void
    {
        $closed = Branch::factory()->create(['status' => Branch::STATUS_CLOSED]);
        $member = Borrower::factory()->create(['branch_id' => $closed->id]);

        $this->saveEntry(['borrower_id' => $member->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['borrower_id' => "Branch {$closed->auditName()} is closed, so no new loans can be made there."]);

        // A branch waits to close only once suspended (Phase 6).
        $closing = Branch::factory()->create(['status' => Branch::STATUS_SUSPENDED]);
        BranchClosure::query()->create(['branch_id' => $closing->id, 'status' => BranchClosure::STATUS_PENDING, 'effective_on' => '2026-12-31', 'reason' => 'Merging', 'requested_by' => $this->admin->id]);
        $waiting = Borrower::factory()->create(['branch_id' => $closing->id]);

        $this->saveEntry(['borrower_id' => $waiting->id, 'external_loan_no' => 'MCC-0002'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['borrower_id' => "Branch {$closing->auditName()} is suspended, so no new loans can be made there."]);

        $this->assertSame(0, Loan::query()->whereIn('external_loan_no', ['MCC-0001', 'MCC-0002'])->count());
    }

    public function test_a_branch_closed_after_the_check_is_refused_at_the_save(): void
    {
        // The request's check passed; the branch closes before the write's
        // branch lock is taken.
        $this->app->resolving(BranchWriteGuard::class, function (): void {
            Branch::query()->whereKey($this->branch->id)->update(['status' => Branch::STATUS_CLOSED]);
        });

        $this->saveEntry()
            ->assertStatus(422)
            ->assertJsonValidationErrors(['borrower_id' => "Branch {$this->branch->fresh()->auditName()} is closed, so no new loans can be made there."]);

        $this->assertFalse(Loan::query()->where('external_loan_no', 'MCC-0001')->exists());
    }
}
