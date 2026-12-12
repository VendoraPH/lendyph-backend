<?php

namespace Tests\Traits;

use App\Models\Borrower;
use App\Models\LoanProduct;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

/**
 * Fixtures for the Add Existing Loan quick entry (`POST /existing-loans`).
 *
 * Today is Dec 9, 2026 in Manila. The default entry is the contract's own
 * example: ₱10,000.00 at 3% a month, 12 monthly periods from Jan 15, 2026,
 * with ten periods paid in full and the eleventh's interest paid, as of today.
 */
trait BuildsExistingLoans
{
    use SetupLendyPH;

    protected LoanProduct $product;

    protected Borrower $member;

    protected function setUpExistingLoans(string $today = '2026-12-09 10:00'): void
    {
        $this->travelTo(Carbon::parse($today, 'Asia/Manila'));
        $this->seedAndLogin();

        $this->product = LoanProduct::factory()->create([
            'name' => 'Regular Loan',
            'interest_rate' => 3.0,
            'interest_method' => 'straight',
            'term' => 12,
            'max_term' => 24,
            'frequency' => 'monthly',
            'penalty_rate' => 2.0,
            'grace_period_days' => 3,
            'min_amount' => 1000,
            'max_amount' => 1000000,
        ]);

        $this->member = Borrower::factory()->create(['branch_id' => $this->branch->id, 'status' => 'active']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function entry(array $overrides = []): array
    {
        return array_merge([
            'borrower_id' => $this->member->id,
            'loan_product_id' => $this->product->id,
            'external_loan_no' => 'MCC-0001',
            'purpose' => 'Store capital',
            'principal_amount' => '10000.00',
            'interest_rate' => '3',
            'payment_frequency' => 'monthly',
            'term_in_months' => 12,
            'date_released' => '2026-01-15',
            'maturity_date' => null,
            'interest_amount' => null,
            'processing_fee' => '100.00',
            'service_fee' => null,
            'other_fee_detail' => null,
            'other_fee_amount' => null,
            'as_of_date' => '2026-12-09',
            'principal_balance' => '1666.70',
            'interest_balance' => '300.00',
            // Fixtures save several loans of the same figures for one member,
            // so they confirm a likely duplicate; ExistingLoanSaveGuardsTest
            // covers the warning itself (CRM task LLMP-1 review, M1b).
            'confirm_duplicate' => true,
        ], $overrides);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function previewEntry(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/existing-loans/preview', $this->entry($overrides));
    }

    /** @param  array<string, mixed>  $overrides */
    protected function saveEntry(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/existing-loans', $this->entry($overrides));
    }

    /**
     * A staff user holding exactly `$permissions`, in `$branchIds` only.
     *
     * @param  list<string>  $permissions
     * @param  list<int>  $branchIds
     */
    protected function staffWith(array $permissions, array $branchIds): User
    {
        $role = Role::create(['name' => 'existing_loan_probe_'.Str::lower(Str::random(8)), 'guard_name' => 'web']);
        $role->givePermissionTo($permissions);
        $user = User::factory()->create(['branch_id' => $branchIds[0] ?? null]);
        $user->branches()->sync($branchIds);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }
}
