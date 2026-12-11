<?php

namespace App\Services\VendorUsage;

use App\Models\BillableEvent;
use App\Models\Loan;
use App\Models\VendorUsageSetting;
use App\Services\Accounting\Money;
use App\Services\CsvImport\ImportedLoanWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The usage feed (CRM sales wave S4, contract A), read from the site's own
 * billing record, `billable_events`, never from `loans` directly (S4-L1). A
 * loan's principal is joined in only to be shown while amount sharing is on.
 *
 * - Kinds: a `loan_release` with no source loan is `new_release`, with one
 *   `restructure_release`; a registration charge is
 *   `existing_loan_registration` (the wizard and the quick entry, S4-L2).
 *   Data Import loans write no ledger row, so they never appear.
 * - A voided registration's reversal is its own record with its charge's
 *   `ref` (S4-L3).
 * - Each record is exactly `ref`, `kind`, `entry`, `occurred_at` (Manila,
 *   ISO 8601 with +08:00) and, only while sharing is on, `principal`
 *   (S4-L5). Nothing else.
 * - Order: `occurred_at`, then the ledger id. `since` and `until` bound
 *   `occurred_at` (inclusive start, exclusive end); the cursor carries the
 *   last record's ledger id and `occurred_at`.
 */
final class VendorUsageFeed
{
    public const KIND_NEW_RELEASE = 'new_release';

    public const KIND_RESTRUCTURE_RELEASE = 'restructure_release';

    public const KIND_REGISTRATION = 'existing_loan_registration';

    /** Every kind, in the order totals list them. */
    public const KINDS = [self::KIND_NEW_RELEASE, self::KIND_RESTRUCTURE_RELEASE, self::KIND_REGISTRATION];

    public const ENTRIES = ['charge', 'reversal'];

    /** @var array<string, string> each kind in words */
    public const KIND_WORDS = [
        self::KIND_NEW_RELEASE => 'New release',
        self::KIND_RESTRUCTURE_RELEASE => 'Restructure release',
        self::KIND_REGISTRATION => 'Existing loan registration',
    ];

    public const MAX_LIMIT = 500;

    /** The longest window daily totals answer, in days, both ends counted. */
    public const MAX_TOTALS_DAYS = 92;

    private const STORED = 'Y-m-d H:i:s';

    public static function kind(BillableEvent $event): string
    {
        if ($event->event_type === BillableEvent::LOAN_RELEASE) {
            return $event->restructured_from_loan_id === null ? self::KIND_NEW_RELEASE : self::KIND_RESTRUCTURE_RELEASE;
        }

        return self::KIND_REGISTRATION;
    }

    /**
     * One page of the feed.
     *
     * @param  array{id: int, at: string}|null  $after  a decoded cursor
     * @return array{events: list<BillableEvent>, next_cursor: ?string}
     */
    public function page(?Carbon $since, ?Carbon $until, ?array $after, int $limit): array
    {
        $query = $this->ledger()
            ->when($since, fn (Builder $q) => $q->where('billable_events.occurred_at', '>=', self::stored($since)))
            ->when($until, fn (Builder $q) => $q->where('billable_events.occurred_at', '<', self::stored($until)))
            ->when($after, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('billable_events.occurred_at', '>', $after['at'])
                ->orWhere(fn (Builder $same) => $same
                    ->where('billable_events.occurred_at', $after['at'])
                    ->where('billable_events.id', '>', $after['id']))));

        $rows = $query->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $events = $rows->take($limit)->values()->all();
        $last = $events === [] ? null : $events[count($events) - 1];

        return [
            'events' => $events,
            'next_cursor' => $more && $last !== null ? self::encodeCursor($last) : null,
        ];
    }

    /**
     * Counts per Manila day, kind and entry, for days `$from` to `$to` (both
     * counted). Only combinations with an event are listed.
     *
     * @return list<array{date: string, kind: string, entry: string, count: int}>
     */
    public function dailyTotals(string $from, string $to): array
    {
        $start = Carbon::createFromFormat('!Y-m-d', $from, (string) config('app.timezone'));
        $end = Carbon::createFromFormat('!Y-m-d', $to, (string) config('app.timezone'))->addDay();

        $rows = BillableEvent::query()
            ->where('occurred_at', '>=', $start->format(self::STORED))
            ->where('occurred_at', '<', $end->format(self::STORED))
            ->selectRaw('DATE(occurred_at) as day, event_type, entry, (restructured_from_loan_id IS NOT NULL) as restructure, COUNT(*) as events')
            ->groupByRaw('DATE(occurred_at), event_type, entry, (restructured_from_loan_id IS NOT NULL)')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $kind = $row->event_type === BillableEvent::LOAN_RELEASE
                ? ((bool) $row->restructure ? self::KIND_RESTRUCTURE_RELEASE : self::KIND_NEW_RELEASE)
                : self::KIND_REGISTRATION;
            $day = Carbon::parse((string) $row->day)->toDateString();
            $key = $day.'|'.$kind.'|'.$row->entry;
            $counts[$key] = ($counts[$key] ?? 0) + (int) $row->events;
        }

        $totals = [];

        foreach ($counts as $key => $count) {
            [$date, $kind, $entry] = explode('|', $key);
            $totals[] = ['date' => $date, 'kind' => $kind, 'entry' => $entry, 'count' => $count];
        }

        usort($totals, fn (array $a, array $b) => [$a['date'], array_search($a['kind'], self::KINDS, true), array_search($a['entry'], self::ENTRIES, true)]
            <=> [$b['date'], array_search($b['kind'], self::KINDS, true), array_search($b['entry'], self::ENTRIES, true)]);

        return $totals;
    }

    /**
     * One record as the feed (and the signed CSV) sends it: exactly these
     * keys, with `principal` only while amount sharing is on.
     *
     * @return array{ref: string, kind: string, entry: string, occurred_at: string, principal?: string}
     */
    public static function present(VendorUsageSetting $setting, BillableEvent $event): array
    {
        $record = [
            'ref' => VendorUsageKeys::refOf($setting, $event),
            'kind' => self::kind($event),
            'entry' => $event->entry,
            'occurred_at' => self::moment($event),
        ];

        if ($setting->amounts_shared) {
            $record['principal'] = self::principal($event);
        }

        return $record;
    }

    /** The loan's principal in pesos with two decimals, from the joined loan row. */
    public static function principal(BillableEvent $event): string
    {
        return ImportedLoanWriter::pesos(Money::toCentavos((string) ($event->getAttribute('loan_principal') ?? '0')) ?? 0);
    }

    /** The loan's number on this site, from the joined loan row, else the number the event recorded. */
    public static function displayNumber(BillableEvent $event): ?string
    {
        return Loan::displayNumberOf(
            $event->getAttribute('loan_account_number'),
            $event->getAttribute('loan_external_no'),
            $event->getAttribute('loan_application_number'),
        ) ?? $event->loan_display_number;
    }

    /** When it occurred, in Manila with its offset: 2026-12-10T14:03:11+08:00. */
    public static function moment(BillableEvent $event): string
    {
        return $event->occurred_at->copy()->setTimezone((string) config('app.timezone'))->toIso8601String();
    }

    /**
     * The ledger with each event's loan columns joined, oldest first.
     *
     * @return Builder<BillableEvent>
     */
    public function ledger(): Builder
    {
        return BillableEvent::query()
            ->leftJoin('loans', 'loans.id', '=', 'billable_events.loan_id')
            ->select(
                'billable_events.*',
                'loans.principal_amount as loan_principal',
                'loans.loan_account_number as loan_account_number',
                'loans.external_loan_no as loan_external_no',
                'loans.application_number as loan_application_number',
            )
            ->orderBy('billable_events.occurred_at')
            ->orderBy('billable_events.id');
    }

    /**
     * A billing month's events (`billing_period`, YYYY-MM in Manila), oldest first.
     *
     * @return Builder<BillableEvent>
     */
    public function month(string $month): Builder
    {
        return $this->ledger()->where('billable_events.billing_period', $month);
    }

    /**
     * The month's counts per kind and entry, every kind listed.
     *
     * @return array<string, array{charge: int, reversal: int}>
     */
    public function monthCounts(string $month): array
    {
        $counts = array_fill_keys(self::KINDS, ['charge' => 0, 'reversal' => 0]);

        $rows = BillableEvent::query()
            ->where('billing_period', $month)
            ->selectRaw('event_type, entry, (restructured_from_loan_id IS NOT NULL) as restructure, COUNT(*) as events')
            ->groupByRaw('event_type, entry, (restructured_from_loan_id IS NOT NULL)')
            ->get();

        foreach ($rows as $row) {
            $kind = $row->event_type === BillableEvent::LOAN_RELEASE
                ? ((bool) $row->restructure ? self::KIND_RESTRUCTURE_RELEASE : self::KIND_NEW_RELEASE)
                : self::KIND_REGISTRATION;
            $counts[$kind][$row->entry] += (int) $row->events;
        }

        return $counts;
    }

    /** When the ledger's first event occurred, in Manila with its offset, or null when it has none. */
    public function firstEventAt(): ?string
    {
        $first = BillableEvent::query()->orderBy('occurred_at')->orderBy('id')->first();

        return $first === null ? null : self::moment($first);
    }

    public static function encodeCursor(BillableEvent $event): string
    {
        $payload = json_encode(['id' => (int) $event->id, 'at' => $event->occurred_at->copy()->setTimezone((string) config('app.timezone'))->format(self::STORED)], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }

    /**
     * A cursor the feed gave out, or null for anything else.
     *
     * @return array{id: int, at: string}|null
     */
    public static function decodeCursor(string $cursor): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,256}$/', $cursor) !== 1) {
            return null;
        }

        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($data) || ! is_int($data['id'] ?? null) || $data['id'] < 1 || ! is_string($data['at'] ?? null)
            || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $data['at']) !== 1
            || Carbon::canBeCreatedFromFormat($data['at'], self::STORED) === false) {
            return null;
        }

        return ['id' => $data['id'], 'at' => $data['at']];
    }

    /** A moment as the ledger stores it: the Manila wall clock. */
    private static function stored(Carbon $moment): string
    {
        return $moment->copy()->setTimezone((string) config('app.timezone'))->format(self::STORED);
    }
}
