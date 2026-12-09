<?php

namespace App\Services\ExistingLoans\Registration;

use App\Enums\TermUnit;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Services\LoanTermSchedule;
use Carbon\Carbon;

/**
 * What a registration's saved steps describe, read and checked, before
 * anything is written (RegistrationPlanner). Money is whole centavos.
 *
 * `$engineRows` is the release engine's schedule for the original terms
 * (LoanService::buildAmortizationPreview()); `$rows` the schedule the loan is
 * registered with: the engine's, or the adjusted one from step 4.
 */
final class RegistrationPlan
{
    /**
     * @param  array<string, mixed>  $details  step 2, as saved
     * @param  list<array<string, mixed>>  $engineRows
     * @param  list<array{period_number: int, due_date: string, principal_due: int, interest_due: int}>  $rows
     * @param  list<array{fee_id: ?int, name: string, type: string, amount: int, status: string}>  $fees  `fee_id` for a catalog fee
     * @param  list<array{index: int, sequence: int, payment_date: string, amount: int, method: string, reference_number: ?string, remarks: ?string}>  $payments
     * @param  list<array{period_number: int, charged_on: string, amount: int, remarks: ?string}>  $penalties
     */
    public function __construct(
        public readonly LoanProduct $product,
        public readonly int $borrowerId,
        public readonly int $branchId,
        public readonly array $details,
        public readonly Loan $stub,
        public readonly array $engineRows,
        public readonly array $rows,
        public readonly bool $adjusted,
        public readonly array $fees,
        public readonly array $payments,
        public readonly array $penalties,
        public readonly string $asOf,
        public readonly int $scbCentavos,
    ) {}

    /**
     * The day of the month the schedule is anchored to (ScheduleAnchor): the
     * registered schedule's first due date's day, so it follows the First
     * Payment Date and any Step 4 edit of the due dates. A first due date on
     * its month's last day may be a capped later day (Feb 28 for the 31st),
     * so a schedule stepped by calendar month then takes its largest day.
     */
    public function anchorDay(): int
    {
        $first = Carbon::parse((string) $this->rows[0]['due_date']);
        $termUnit = $this->stub->term_unit instanceof TermUnit ? $this->stub->term_unit->value : (string) $this->stub->term_unit;

        if (! $first->isLastOfMonth() || ! LoanTermSchedule::stepsByCalendarMonth($termUnit, (string) $this->stub->frequency)) {
            return $first->day;
        }

        return max(array_map(static fn (array $row): int => Carbon::parse((string) $row['due_date'])->day, $this->rows));
    }

    /**
     * Step 2's co-makers, as member ids.
     *
     * @return list<int>
     */
    public function coMakerIds(): array
    {
        return RegistrationSecurity::ids($this->details['co_maker_ids'] ?? []);
    }

    /**
     * Step 2's collateral, as entered.
     *
     * @return list<int>
     */
    public function collateralIds(): array
    {
        return RegistrationSecurity::ids($this->details['collateral_ids'] ?? []);
    }

    public function principalCentavos(): int
    {
        return (int) $this->details['principal_centavos'];
    }

    public function releaseDate(): string
    {
        return (string) $this->details['date_released'];
    }

    /** The fees deducted from the proceeds, in centavos. */
    public function deductedCentavos(): int
    {
        return array_sum(array_map(
            static fn (array $fee): int => $fee['status'] === 'deducted' ? $fee['amount'] : 0,
            $this->fees,
        ));
    }

    /** The insurance premium still owed (an unpaid premium, D8), in centavos. */
    public function unpaidPremiumCentavos(): int
    {
        return array_sum(array_map(
            static fn (array $fee): int => $fee['status'] === 'unpaid' ? $fee['amount'] : 0,
            $this->fees,
        ));
    }

    /** The whole insurance premium, however it was settled, in centavos. */
    public function premiumCentavos(): int
    {
        return array_sum(array_map(
            static fn (array $fee): int => $fee['type'] === 'insurance_premium' ? $fee['amount'] : 0,
            $this->fees,
        ));
    }
}
