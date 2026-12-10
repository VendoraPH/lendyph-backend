<?php

namespace App\Services\Billing;

use App\Models\Loan;

/**
 * The one hook every Existing Loans registration bills through (plan §4, D6):
 * the wizard's Confirm & Save and the Add Existing Loan quick entry.
 *
 * The quick entry is an Existing Loans registration too, so it records one
 * event per loan from the day billing ships, with no backfill. That is this
 * class's BILLS_QUICK_ENTRY: set it to false and quick-entry loans stop
 * recording events, with nothing else to change. CSV imports never bill
 * (owner question 1's default).
 */
final class ExistingLoanBilling
{
    /** Whether the Add Existing Loan quick entry records a billable event. */
    public const BILLS_QUICK_ENTRY = true;

    public function __construct(private readonly BillableEvents $events) {}

    /** Inside the registration's transaction. */
    public function registered(Loan $loan, string $channel): void
    {
        if ($channel === BillableEvents::CHANNEL_QUICK_ENTRY && ! self::BILLS_QUICK_ENTRY) {
            return;
        }

        $this->events->recordRegistration($loan, $channel);
    }
}
