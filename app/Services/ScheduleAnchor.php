<?php

namespace App\Services;

use App\Models\Loan;

/**
 * The day of the month a loan's calendar-month due dates are anchored to, for
 * every rebuild and roll-forward of its schedule (LoanTermSchedule): the
 * stored `schedule_anchor_day` when set, else its start date's day.
 *
 * Only a loan registered through the Existing Loans wizard stores one: the
 * day of its registered schedule's first due date (set by its First Payment
 * Date or Step 4), since its due dates need not fall on its release day. Every other loan has
 * NULL and keeps its start day, exactly as before.
 */
final class ScheduleAnchor
{
    public static function dayFor(Loan $loan): int
    {
        $stored = $loan->getAttribute('schedule_anchor_day');

        if ($stored !== null && (int) $stored >= 1 && (int) $stored <= 31) {
            return (int) $stored;
        }

        return $loan->start_date->day;
    }
}
