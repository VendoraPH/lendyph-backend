<?php

namespace App\Services\ExistingLoans\Registration;

/**
 * The date rules for step 5's past payments and penalties (plan §3.2, §3.3),
 * shared by the step's own check and the plan's re-check, so a change to the
 * release or as-of date in step 2 is held to the same words.
 */
final class PaymentRules
{
    /** The methods a past payment may have been made by (Record Payment's). */
    public const METHODS = ['cash', 'gcash', 'maya', 'bank_transfer', 'online'];

    /** @var array<string, string> */
    public const METHOD_WORDS = [
        'cash' => 'Cash',
        'gcash' => 'GCash',
        'maya' => 'Maya',
        'bank_transfer' => 'Bank Transfer',
        'online' => 'Online',
    ];

    /**
     * Why a past payment dated `$date` is refused, or null.
     *
     * @param  array<string, mixed>  $details  step 2
     */
    public static function dateRefusal(string $date, array $details): ?string
    {
        $released = (string) ($details['date_released'] ?? '');
        $asOf = (string) ($details['as_of_date'] ?? '');

        if ($released !== '' && $date < $released) {
            return sprintf('The payment date can\'t be before the loan was released (%s).', RegistrationPlanner::day($released));
        }

        if ($asOf !== '' && $date > $asOf) {
            return sprintf('The payment date can\'t be after the balances-as-of date (%s). Record later payments in Lendy with Record Payment.', RegistrationPlanner::day($asOf));
        }

        return null;
    }

    /**
     * Why a past penalty on period `$period` charged on `$chargedOn` is
     * refused, as [field, message] (field `period` or `date`), or null.
     *
     * @param  array<int, string>  $dueDates  each period's due date, by period number
     * @param  array<string, mixed>  $details  step 2
     * @return array{0: string, 1: string}|null
     */
    public static function penaltyRefusal(int $period, string $chargedOn, array $dueDates, array $details): ?array
    {
        if (! isset($dueDates[$period])) {
            return ['period', sprintf('Period %d isn\'t on this loan\'s schedule.', $period)];
        }

        $asOf = (string) ($details['as_of_date'] ?? '');

        // Only a period due before the as-of date: from that date on, Lendy
        // charges the penalties itself (imported_arrears_baseline), and the
        // nightly run would overwrite an entered one.
        if ($asOf !== '' && $dueDates[$period] >= $asOf) {
            return ['period', sprintf(
                $dueDates[$period] === $asOf
                    ? 'Period %d falls due on %s, the balances-as-of date (%s). Lendy charges its penalties from then on.'
                    : 'Period %d falls due on %s, after the balances-as-of date (%s). Lendy charges its penalties from then on.',
                $period,
                RegistrationPlanner::day($dueDates[$period]),
                RegistrationPlanner::day($asOf),
            )];
        }

        if ($chargedOn < $dueDates[$period]) {
            return ['date', sprintf(
                'A penalty on period %d can\'t be charged before the period fell due (%s).',
                $period,
                RegistrationPlanner::day($dueDates[$period]),
            )];
        }

        if ($asOf !== '' && $chargedOn > $asOf) {
            return ['date', sprintf(
                'A past penalty can\'t be charged after the balances-as-of date (%s). Lendy charges penalties from then on.',
                RegistrationPlanner::day($asOf),
            )];
        }

        return null;
    }
}
