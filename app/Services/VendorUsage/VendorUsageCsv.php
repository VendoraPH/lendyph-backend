<?php

namespace App\Services\VendorUsage;

use App\Models\User;
use App\Models\VendorUsageSetting;
use App\Services\Billing\UsageReport;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The signed monthly CSV (CRM sales wave S4, S4-L11, contract B), the same
 * file for the settings page's download and the CRM's upload:
 *
 *     ref,kind,entry,occurred_at,principal
 *     <one row per event of the month, in occurred_at order>
 *     #signature,ed25519,<host>,<YYYY-MM>,<fingerprint>,<base64 signature>
 *
 * `principal` is filled only while amount sharing is on. The detached
 * Ed25519 signature covers signedBytes(): the label
 * "vendora-usage-csv:v1\n<host>\n<YYYY-MM>\n<fingerprint>\n" followed by
 * every byte before the signature line, the last row's newline included. So
 * the host, month and fingerprint the last line names are signed too, and a
 * file can't be relabelled as another month or site (security review of
 * #456). The signature line ends with its own newline. Each download writes
 * one audit row.
 *
 * Only a month that has ended in Manila is signed: a file for the current or
 * a future month would be empty or partial, yet pass later as that month's
 * whole file (security re-review of #456).
 */
final class VendorUsageCsv
{
    public const HEADER = 'ref,kind,entry,occurred_at,principal';

    /** The first line of the signed label: the format and its version. */
    public const SIGNED_LABEL = 'vendora-usage-csv:v1';

    public const NO_KEYS = 'The usage file is signed with this site\'s key, which is made when the feed is first turned on or the first token is issued. Do one of those first.';

    public function __construct(private readonly VendorUsageFeed $feed) {}

    /**
     * @return array{csv: string, filename: string, count: int}
     */
    public function build(string $month, User $by): array
    {
        $refusal = self::notEndedYet($month);

        if ($refusal !== null) {
            throw ValidationException::withMessages(['month' => $refusal]);
        }

        $setting = VendorUsageSetting::current();

        if (! $setting->hasKeys()) {
            throw new HttpResponseException(response()->json(['message' => self::NO_KEYS], 409));
        }

        $lines = [self::HEADER];

        foreach ($this->feed->month($month)->cursor() as $event) {
            $record = VendorUsageFeed::present($setting, $event);
            $lines[] = implode(',', [$record['ref'], $record['kind'], $record['entry'], $record['occurred_at'], $record['principal'] ?? '']);
        }

        $count = count($lines) - 1;
        $body = implode("\n", $lines)."\n";
        $host = VendorUsageSite::host();
        $fingerprint = (string) VendorUsageKeys::fingerprint($setting);
        $signature = VendorUsageKeys::sign($setting, self::signedBytes($host, $month, $fingerprint, $body));

        VendorUsageAudit::change(
            VendorUsageAudit::EXPORTED,
            $setting,
            $by,
            null,
            ['month' => $month, 'events' => $count, 'fingerprint' => $fingerprint, 'amounts_shared' => (bool) $setting->amounts_shared],
            sprintf(
                'Vendora usage for %s downloaded: %d %s, signed with key %s.',
                UsageReport::monthWords($month),
                $count,
                $count === 1 ? 'event' : 'events',
                $fingerprint,
            ),
        );

        return [
            'csv' => $body.implode(',', ['#signature', 'ed25519', $host, $month, $fingerprint, $signature])."\n",
            'filename' => sprintf('vendora-usage-%s-%s.csv', $host, $month),
            'count' => $count,
        ];
    }

    /**
     * What the signature covers: the label binding the site, the month and
     * the key, then the file's body (every byte before the signature line).
     */
    public static function signedBytes(string $host, string $month, string $fingerprint, string $body): string
    {
        return self::SIGNED_LABEL."\n".$host."\n".$month."\n".$fingerprint."\n".$body;
    }

    /**
     * The refusal for a month that hasn't ended in Manila yet, or null once it
     * has: "Usage for December 2026 can be downloaded once the month has
     * ended, from January 1, 2027."
     */
    public static function notEndedYet(string $month): ?string
    {
        $next = Carbon::createFromFormat('!Y-m', $month, (string) config('app.timezone'))->addMonthNoOverflow();

        if (now()->setTimezone((string) config('app.timezone'))->greaterThanOrEqualTo($next)) {
            return null;
        }

        return sprintf(
            'Usage for %s can be downloaded once the month has ended, from %s.',
            UsageReport::monthWords($month),
            $next->format('F j, Y'),
        );
    }
}
