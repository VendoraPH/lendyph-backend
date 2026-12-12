<?php

namespace Tests\Traits;

use App\Models\Loan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Fixtures for the Existing Loans Registration wizard
 * (`/existing-loans/registrations`, notes/existing-loans/plan.md).
 *
 * Today is Dec 9, 2026 in Manila. The default loan is ₱12,000.00 at 3% a
 * month, straight, 12 monthly periods from Jan 15, 2026: ₱1,000.00 principal
 * and ₱360.00 interest a period, due on the 15th from Feb 15, 2026. Ten
 * periods (Feb 15 to Nov 15) fall due before the as-of date, Dec 9, 2026.
 */
trait BuildsRegistrations
{
    use BuildsExistingLoans;

    protected function setUpRegistrations(string $today = '2026-12-09 10:00'): void
    {
        $this->setUpExistingLoans($today);
        config(['existing_loans.enabled' => true]);
    }

    /**
     * Step 2's fields.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function details(array $overrides = []): array
    {
        return array_merge([
            'external_loan_no' => 'OLD-0001',
            'loan_product_id' => $this->product->id,
            'principal_amount' => '12000.00',
            'interest_rate' => '3',
            'term' => 12,
            'frequency' => 'monthly',
            'date_released' => '2026-01-15',
            'as_of_date' => '2026-12-09',
            'purpose' => 'Store capital',
            // As BuildsExistingLoans::entry(): fixtures confirm a likely
            // duplicate; ExistingLoanSaveGuardsTest covers the warning.
            'confirm_duplicate' => true,
        ], $overrides);
    }

    /**
     * `$count` payments of `$amount`, each on its period's due date (the 15th,
     * from Feb 15, 2026).
     *
     * @return list<array<string, mixed>>
     */
    protected function onTimePayments(int $count, string $amount = '1360.00'): array
    {
        $payments = [];

        for ($i = 0; $i < $count; $i++) {
            $payments[] = [
                'payment_date' => Carbon::parse('2026-02-15')->addMonthsNoOverflow($i)->toDateString(),
                'amount' => $amount,
                'method' => 'cash',
                'reference_number' => 'OR-'.(1001 + $i),
            ];
        }

        return $payments;
    }

    protected function startDraft(): int
    {
        return (int) $this->postJson('/api/existing-loans/registrations')->assertCreated()->json('data.id');
    }

    /** @param  array<string, mixed>  $body */
    protected function step(int $id, string $step, array $body): TestResponse
    {
        return $this->putJson("/api/existing-loans/registrations/{$id}/steps/{$step}", $body);
    }

    /**
     * A draft with the member, details, fees and payments steps saved.
     *
     * @param  array<string, mixed>  $details
     * @param  list<array<string, mixed>>|null  $payments  ten on-time payments when null
     * @param  list<array<string, mixed>>  $penalties
     * @param  list<array<string, mixed>>  $fees
     */
    protected function draft(array $details = [], ?array $payments = null, array $penalties = [], array $fees = []): int
    {
        $id = $this->startDraft();

        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();
        $this->step($id, 'details', $this->details($details))->assertOk();
        $this->step($id, 'fees', ['items' => $fees])->assertOk();
        $this->step($id, 'payments', [
            'payments' => $payments ?? $this->onTimePayments(10),
            'penalties' => $penalties,
        ])->assertOk();

        return $id;
    }

    protected function preview(int $id): TestResponse
    {
        return $this->postJson("/api/existing-loans/registrations/{$id}/preview");
    }

    /** @param  array<string, string>  $recorded */
    protected function reconcile(int $id, array $recorded): TestResponse
    {
        return $this->step($id, 'reconciliation', ['recorded' => $recorded]);
    }

    /** The record's balances for the default draft: ten periods paid. */
    protected function matchingRecord(): array
    {
        return ['principal' => '2000.00', 'interest' => '720.00', 'penalty' => '0.00', 'insurance' => '0.00'];
    }

    /** @param  array<string, mixed>  $body */
    protected function confirm(int $id, ?string $key = null, array $body = []): TestResponse
    {
        return $this->postJson(
            "/api/existing-loans/registrations/{$id}/confirm",
            $body,
            ['Idempotency-Key' => $key ?? (string) Str::uuid()],
        );
    }

    /**
     * The default draft, reconciled and confirmed.
     *
     * @param  array<string, mixed>  $details
     */
    protected function registered(array $details = []): Loan
    {
        $id = $this->draft($details);
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        return Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));
    }
}
