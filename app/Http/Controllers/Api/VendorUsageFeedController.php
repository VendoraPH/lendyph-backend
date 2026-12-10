<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillableEvent;
use App\Models\VendorUsageSetting;
use App\Services\VendorUsage\VendorUsageAudit;
use App\Services\VendorUsage\VendorUsageFeed;
use App\Services\VendorUsage\VendorUsageKeys;
use App\Services\VendorUsage\VendorUsageSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * The usage feed v1 (CRM sales wave S4, contract A), read by Vendora's CRM
 * with this site's usage token, outside the staff routes. Billing metadata
 * only: each event's anonymous `ref`, kind, entry and time, plus the loan's
 * principal while the site shares amounts. Every answer that succeeds writes
 * one audit row by actor type `vendor`.
 */
class VendorUsageFeedController extends Controller
{
    private const DATE_TIME = 'Y-m-d\TH:i:sP';

    public function __construct(private readonly VendorUsageFeed $feed) {}

    #[OA\Get(
        path: '/api/vendor-usage/v1/events',
        summary: 'Usage events (Vendora CRM)',
        description: 'Bearer `vu_` usage token. Each event is exactly {ref, kind (new_release, restructure_release, existing_loan_registration), entry (charge, reversal), occurred_at (ISO 8601, +08:00)} plus `principal` (2-decimal string) only while the site shares amounts. Ordered by occurred_at, then the ledger id. `since` (inclusive) and `until` (exclusive) are ISO date-times with an offset; `limit` 1–500 (500); `next_cursor` is null on the last page. 401 for a missing or revoked token, 403 for an address not allowed, 404 while the feed is off, 429 past 30 calls a minute.',
        tags: ['Vendora Billing Link'],
        parameters: [
            new OA\Parameter(name: 'since', in: 'query', required: false, schema: new OA\Schema(type: 'string', example: '2026-12-01T00:00:00+08:00')),
            new OA\Parameter(name: 'until', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'cursor', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', example: 500)),
        ],
        responses: [
            new OA\Response(response: 200, description: '{data: Event[], next_cursor, site: {host, amounts_shared}, generated_at}'),
            new OA\Response(response: 401, description: 'The usage token is missing, revoked or wrong'),
            new OA\Response(response: 403, description: 'This address may not read the usage feed'),
            new OA\Response(response: 404, description: 'The feed is off'),
            new OA\Response(response: 422, description: 'A bad filter'),
            new OA\Response(response: 429, description: 'Too many reads'),
        ],
    )]
    public function events(Request $request): JsonResponse
    {
        $input = [
            'since' => self::plusSign($request->query('since')),
            'until' => self::plusSign($request->query('until')),
            'cursor' => $request->query('cursor'),
            'limit' => $request->query('limit'),
        ];

        $validated = Validator::make($input, [
            'since' => ['nullable', 'string', 'date_format:'.self::DATE_TIME],
            'until' => ['nullable', 'string', 'date_format:'.self::DATE_TIME],
            'cursor' => ['nullable', 'string', 'max:256'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.VendorUsageFeed::MAX_LIMIT],
        ], [
            'since.string' => 'Send since as a date and time with its offset, like 2026-12-01T00:00:00+08:00.',
            'since.date_format' => 'Send since as a date and time with its offset, like 2026-12-01T00:00:00+08:00.',
            'until.string' => 'Send until as a date and time with its offset, like 2027-01-01T00:00:00+08:00.',
            'until.date_format' => 'Send until as a date and time with its offset, like 2027-01-01T00:00:00+08:00.',
            'cursor.string' => 'This cursor isn\'t one the feed gave out.',
            'cursor.max' => 'This cursor isn\'t one the feed gave out.',
            'limit.integer' => 'The limit is a whole number from 1 to 500.',
            'limit.min' => 'The limit is a whole number from 1 to 500.',
            'limit.max' => 'The limit is a whole number from 1 to 500.',
        ])->validate();

        $since = isset($validated['since']) ? Carbon::createFromFormat(self::DATE_TIME, $validated['since']) : null;
        $until = isset($validated['until']) ? Carbon::createFromFormat(self::DATE_TIME, $validated['until']) : null;

        if ($since !== null && $until !== null && ! $until->greaterThan($since)) {
            throw ValidationException::withMessages(['until' => 'Until must be later than since.']);
        }

        $after = null;

        if (isset($validated['cursor'])) {
            $after = VendorUsageFeed::decodeCursor($validated['cursor'])
                ?? throw ValidationException::withMessages(['cursor' => 'This cursor isn\'t one the feed gave out.']);
        }

        $setting = VendorUsageSetting::current();
        $page = $this->feed->page($since, $until, $after, (int) ($validated['limit'] ?? VendorUsageFeed::MAX_LIMIT));
        $events = $page['events'];

        $first = $events[0] ?? null;
        $last = $events === [] ? null : $events[count($events) - 1];

        VendorUsageAudit::read(
            $request,
            $setting,
            VendorUsageAudit::ENDPOINT_EVENTS,
            count($events),
            self::day($since) ?? ($first === null ? null : self::eventDay($first)),
            ($until === null ? null : self::day($until->copy()->subSecond())) ?? ($last === null ? null : self::eventDay($last)),
        );

        return response()->json([
            'data' => array_map(fn (BillableEvent $event): array => VendorUsageFeed::present($setting, $event), $events),
            'next_cursor' => $page['next_cursor'],
            'site' => self::site($setting),
            'generated_at' => now()->setTimezone((string) config('app.timezone'))->toIso8601String(),
        ]);
    }

    #[OA\Get(
        path: '/api/vendor-usage/v1/daily-totals',
        summary: 'Usage counts per day (Vendora CRM)',
        description: 'Bearer `vu_` usage token. Counts per Manila day, kind and entry, from `from` to `to` (Y-m-d, both counted, at most 92 days). Only combinations with an event are listed.',
        tags: ['Vendora Billing Link'],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '2026-12-01')),
            new OA\Parameter(name: 'to', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '2026-12-31')),
        ],
        responses: [
            new OA\Response(response: 200, description: '{data: [{date, kind, entry, count}], site: {host, amounts_shared}}'),
            new OA\Response(response: 422, description: 'A bad date or a window over 92 days'),
        ],
    )]
    public function dailyTotals(Request $request): JsonResponse
    {
        $validated = Validator::make($request->query(), [
            'from' => ['required', 'string', 'date_format:Y-m-d'],
            'to' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from'],
        ], [
            'from.required' => 'Send from as a date, like 2026-12-01.',
            'from.string' => 'Send from as a date, like 2026-12-01.',
            'from.date_format' => 'Send from as a date, like 2026-12-01.',
            'to.required' => 'Send to as a date, like 2026-12-31.',
            'to.string' => 'Send to as a date, like 2026-12-31.',
            'to.date_format' => 'Send to as a date, like 2026-12-31.',
            'to.after_or_equal' => 'To can\'t be before from.',
        ])->validate();

        $days = Carbon::createFromFormat('!Y-m-d', $validated['from'])->diffInDays(Carbon::createFromFormat('!Y-m-d', $validated['to'])) + 1;

        if ($days > VendorUsageFeed::MAX_TOTALS_DAYS) {
            throw ValidationException::withMessages(['to' => 'Daily totals cover at most 92 days at a time.']);
        }

        $setting = VendorUsageSetting::current();
        $totals = $this->feed->dailyTotals($validated['from'], $validated['to']);

        VendorUsageAudit::read(
            $request,
            $setting,
            VendorUsageAudit::ENDPOINT_TOTALS,
            array_sum(array_column($totals, 'count')),
            $validated['from'],
            $validated['to'],
        );

        return response()->json(['data' => $totals, 'site' => self::site($setting)]);
    }

    #[OA\Get(
        path: '/api/vendor-usage/v1/key',
        summary: 'The signed CSV\'s public key (Vendora CRM)',
        description: 'Bearer `vu_` usage token. The site\'s Ed25519 public key (base64 of 32 bytes) and its fingerprint (the first 16 hex characters of the SHA-256 of the 32 raw bytes).',
        tags: ['Vendora Billing Link'],
        responses: [new OA\Response(response: 200, description: '{algorithm: "ed25519", public_key, fingerprint}')],
    )]
    public function key(Request $request): JsonResponse
    {
        $setting = VendorUsageSetting::current();

        VendorUsageAudit::read($request, $setting, VendorUsageAudit::ENDPOINT_KEY, null, null, null);

        return response()->json([
            'algorithm' => 'ed25519',
            'public_key' => $setting->signing_public_key,
            'fingerprint' => VendorUsageKeys::fingerprint($setting),
        ]);
    }

    /** @return array{host: string, amounts_shared: bool} */
    private static function site(VendorUsageSetting $setting): array
    {
        return ['host' => VendorUsageSite::host(), 'amounts_shared' => (bool) $setting->amounts_shared];
    }

    /**
     * A date-time whose `+` arrived as a space (an unencoded query string),
     * put back: "2026-12-01T00:00:00 08:00" is "2026-12-01T00:00:00+08:00".
     */
    private static function plusSign(mixed $value): mixed
    {
        return is_string($value) && preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}) (\d{2}:\d{2})$/', $value, $m) === 1
            ? $m[1].'+'.$m[2]
            : $value;
    }

    private static function day(?Carbon $moment): ?string
    {
        return $moment?->copy()->setTimezone((string) config('app.timezone'))->toDateString();
    }

    private static function eventDay(BillableEvent $event): string
    {
        return $event->occurred_at->copy()->setTimezone((string) config('app.timezone'))->toDateString();
    }
}
