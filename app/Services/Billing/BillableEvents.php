<?php

namespace App\Services\Billing;

use App\Models\BillableEvent;
use App\Models\Loan;
use App\Services\Accounting\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;

/**
 * The deployment's append-only usage ledger for Vendora's CRM (plan §4, D6,
 * D7). Each write goes inside the caller's transaction, so a registration or
 * release that rolls back leaves no event. The unique index (`event_type`,
 * `loan_id`, `entry`) makes a second charge or a second reversal for one loan
 * impossible; a repeat call answers the row already there.
 *
 * Lendy records only the list amount (`EXISTING_LOAN_REGISTRATION_FEE`) and
 * billing metadata. It never prices a subscriber's contract or computes an
 * invoice; the CRM does.
 */
final class BillableEvents
{
    public const CHANNEL_WIZARD = 'wizard';

    public const CHANNEL_QUICK_ENTRY = 'quick_entry';

    public const CHANNEL_RELEASE = 'release';

    /**
     * One `existing_loan_registration` event for `$loan`, at the configured
     * list amount, in the registration month in Manila.
     */
    public function recordRegistration(Loan $loan, string $channel): BillableEvent
    {
        return $this->charge($loan, BillableEvent::EXISTING_LOAN_REGISTRATION, $channel, self::registrationFeeCentavos());
    }

    /**
     * One `loan_release` event for a loan's first release in Lendy. The CRM
     * prices it, so its list amount is 0. A release of a restructure names the
     * loan it replaced.
     */
    public function recordRelease(Loan $loan): BillableEvent
    {
        return $this->charge(
            $loan,
            BillableEvent::LOAN_RELEASE,
            self::CHANNEL_RELEASE,
            0,
            $loan->source_loan_id === null ? null : (int) $loan->source_loan_id,
        );
    }

    /**
     * Append the reversal of `$event` (a void), linked to it, for the CRM to
     * decide any credit. The original is never changed or deleted. Reversing
     * twice answers the reversal already there.
     */
    public function reverse(BillableEvent $event): BillableEvent
    {
        if ($event->entry !== 'charge') {
            throw new LogicException('Only a charge is reversed; a reversal is never reversed.');
        }

        $existing = BillableEvent::query()->where('reverses_event_id', $event->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $now = Carbon::now();

        return BillableEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'event_type' => $event->event_type,
            'entry' => 'reversal',
            'channel' => $event->channel,
            'loan_id' => $event->loan_id,
            'loan_display_number' => $event->loan_display_number,
            'restructured_from_loan_id' => $event->restructured_from_loan_id,
            'occurred_at' => $now,
            'billing_period' => self::period($now),
            'list_amount_centavos' => -$event->list_amount_centavos,
            'currency' => $event->currency,
            'reverses_event_id' => $event->id,
        ]);
    }

    /** The registration charge's list price (plan D6): ₱20.00. */
    public const LIST_PRICE_CENTAVOS = 2000;

    /**
     * The per-site list amount of the registration charge, in centavos. An
     * explicit 0 (or 0.00) means no charge on this site. A value that can't
     * be read as pesos, or a negative one, keeps the ₱20.00 list price and
     * logs a warning: a typo never turns billing off.
     */
    public static function registrationFeeCentavos(): int
    {
        $configured = config('existing_loans.registration_fee', '20.00');
        $centavos = is_scalar($configured) ? Money::toCentavos(trim((string) $configured)) : null;

        if ($centavos === null || $centavos < 0) {
            Log::warning('EXISTING_LOAN_REGISTRATION_FEE is not an amount in pesos; the ₱20.00 list price applies.');

            return self::LIST_PRICE_CENTAVOS;
        }

        return $centavos;
    }

    /** `YYYY-MM` of `$moment` in the app timezone (Manila). */
    public static function period(Carbon $moment): string
    {
        return $moment->copy()->setTimezone((string) config('app.timezone'))->format('Y-m');
    }

    private function charge(Loan $loan, string $type, string $channel, int $centavos, ?int $restructuredFrom = null): BillableEvent
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A billable event is written inside the transaction that registers or releases the loan.');
        }

        $existing = BillableEvent::query()
            ->where('event_type', $type)
            ->where('loan_id', $loan->id)
            ->where('entry', 'charge')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $now = Carbon::now();

        return BillableEvent::query()->create([
            'uuid' => (string) Str::uuid(),
            'event_type' => $type,
            'entry' => 'charge',
            'channel' => $channel,
            'loan_id' => $loan->id,
            'loan_display_number' => $loan->displayNumber(),
            'restructured_from_loan_id' => $restructuredFrom,
            'occurred_at' => $now,
            'billing_period' => self::period($now),
            'list_amount_centavos' => $centavos,
            'currency' => 'PHP',
        ]);
    }
}
