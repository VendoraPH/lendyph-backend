<?php

namespace App\Services\Billing;

use App\Models\BillableEvent;
use App\Services\AuditLogService;
use App\Services\CsvImport\ImportedLoanWriter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Settings → Usage and its monthly export (Existing Loans plan §4, D6): the
 * deployment's billable events for one billing month (`billing_period`,
 * YYYY-MM in Manila), read from the append-only usage ledger.
 *
 * The page is for the site's own admin, so each event names its loan's
 * display number. The export is for Vendora's CRM and carries billing
 * metadata only (Arvin, 2026-12-03): each event's uuid (its anonymised
 * reference), type, entry, when it occurred, its billing month, its list
 * amount and currency, and the uuid it reverses. Never the internal loan id,
 * the display number, names, member codes, amounts lent or contacts.
 *
 * The CSV's last line is `sha256,<hex>`: the SHA-256 of every byte before
 * that line, so the CRM can tell a file that was cut short or changed. Each
 * export writes one audit row (`usage_exported`) with the month, the count
 * and the checksum.
 */
final class UsageReport
{
    /** The format the month is asked in. */
    public const MONTH_PATTERN = '/^\d{4}-(0[1-9]|1[0-2])$/';

    public const MONTH_REFUSAL = 'Choose a month as YYYY-MM, for example 2026-12.';

    public const CSV_HEADER = ['uuid', 'event_type', 'entry', 'occurred_at', 'billing_period', 'list_amount', 'currency', 'reverses_uuid'];

    /** @var array<string, string> each event type in words, in the order the totals list them */
    public const TYPE_WORDS = [
        BillableEvent::EXISTING_LOAN_REGISTRATION => 'Existing loan registration',
        BillableEvent::LOAN_RELEASE => 'Loan release',
    ];

    /** @var array<string, string> */
    public const ENTRY_WORDS = ['charge' => 'Charge', 'reversal' => 'Reversal'];

    public static function isMonth(mixed $month): bool
    {
        return is_string($month) && preg_match(self::MONTH_PATTERN, $month) === 1;
    }

    /** "2026-12" → "December 2026". */
    public static function monthWords(string $month): string
    {
        return Carbon::createFromFormat('!Y-m', $month)->format('F Y');
    }

    /** One page of the month's events, oldest first. */
    public function page(string $month, int $perPage): LengthAwarePaginator
    {
        return $this->events($month)->paginate($perPage);
    }

    /**
     * The month's totals per event type, every type listed (zero when it has
     * none): charges, reversals, the net count and the net list amount.
     *
     * @return array{types: list<array{event_type: string, label: string, charges: int, reversals: int, count: int, list_amount: string}>, list_amount: string}
     */
    public function totals(string $month): array
    {
        $rows = BillableEvent::query()
            ->where('billing_period', $month)
            ->selectRaw('event_type, entry, COUNT(*) as events, COALESCE(SUM(list_amount_centavos), 0) as centavos')
            ->groupBy('event_type', 'entry')
            ->get();

        $types = [];
        $all = 0;

        foreach (array_unique([...array_keys(self::TYPE_WORDS), ...$rows->pluck('event_type')->all()]) as $type) {
            $charges = (int) $rows->where('event_type', $type)->where('entry', 'charge')->sum('events');
            $reversals = (int) $rows->where('event_type', $type)->where('entry', 'reversal')->sum('events');
            $centavos = (int) $rows->where('event_type', $type)->sum('centavos');
            $all += $centavos;

            $types[] = [
                'event_type' => $type,
                'label' => self::TYPE_WORDS[$type] ?? ucfirst(str_replace('_', ' ', $type)),
                'charges' => $charges,
                'reversals' => $reversals,
                'count' => $charges - $reversals,
                'list_amount' => ImportedLoanWriter::pesos($centavos),
            ];
        }

        return ['types' => $types, 'list_amount' => ImportedLoanWriter::pesos($all)];
    }

    /**
     * One event as the page shows it.
     *
     * @return array<string, mixed>
     */
    public function row(BillableEvent $event): array
    {
        return [
            'uuid' => $event->uuid,
            'event_type' => $event->event_type,
            'event_type_label' => self::TYPE_WORDS[$event->event_type] ?? ucfirst(str_replace('_', ' ', $event->event_type)),
            'entry' => $event->entry,
            'entry_label' => self::ENTRY_WORDS[$event->entry] ?? ucfirst($event->entry),
            'occurred_at' => self::moment($event),
            'billing_period' => $event->billing_period,
            'list_amount' => ImportedLoanWriter::pesos((int) $event->list_amount_centavos),
            'currency' => $event->currency,
            'reverses_uuid' => $event->getAttribute('reverses_uuid'),
            'loan_display_number' => $event->loan_display_number,
        ];
    }

    /**
     * The month's export and its checksum, audited. `$userId` null is the
     * console (`usage:export`), audited as a system change.
     *
     * @return array{csv: string, checksum: string, count: int}
     */
    public function export(string $month, ?int $userId): array
    {
        $lines = [implode(',', self::CSV_HEADER)];
        $count = 0;

        foreach ($this->events($month)->cursor() as $event) {
            $lines[] = implode(',', [
                $event->uuid,
                $event->event_type,
                $event->entry,
                self::moment($event),
                $event->billing_period,
                ImportedLoanWriter::pesos((int) $event->list_amount_centavos),
                $event->currency,
                (string) $event->getAttribute('reverses_uuid'),
            ]);
            $count++;
        }

        $body = implode("\n", $lines)."\n";
        $checksum = hash('sha256', $body);

        AuditLogService::log(
            action: 'usage_exported',
            newValues: ['month' => $month, 'events' => $count, 'sha256' => $checksum],
            description: sprintf(
                'Usage for %s exported%s: %d %s, SHA-256 %s.',
                self::monthWords($month),
                $userId === null ? ' from the console' : '',
                $count,
                $count === 1 ? 'event' : 'events',
                $checksum,
            ),
            userId: $userId,
            asSystem: $userId === null,
        );

        return ['csv' => $body.'sha256,'.$checksum."\n", 'checksum' => $checksum, 'count' => $count];
    }

    /**
     * The month's events with the uuid each reversal reverses, oldest first.
     *
     * @return Builder<BillableEvent>
     */
    private function events(string $month): Builder
    {
        return BillableEvent::query()
            ->where('billable_events.billing_period', $month)
            ->leftJoin('billable_events as reversed', 'reversed.id', '=', 'billable_events.reverses_event_id')
            ->select('billable_events.*', 'reversed.uuid as reverses_uuid')
            ->orderBy('billable_events.occurred_at')
            ->orderBy('billable_events.id');
    }

    /** When it occurred, in Manila with its offset: 2026-12-09T10:00:00+08:00. */
    private static function moment(BillableEvent $event): string
    {
        return $event->occurred_at->copy()->setTimezone((string) config('app.timezone'))->toIso8601String();
    }
}
