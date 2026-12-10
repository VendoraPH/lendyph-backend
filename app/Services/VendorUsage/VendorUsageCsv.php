<?php

namespace App\Services\VendorUsage;

use App\Models\User;
use App\Models\VendorUsageSetting;
use App\Services\Billing\UsageReport;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The signed monthly CSV (CRM sales wave S4, S4-L11, contract B), the same
 * file for the settings page's download and the CRM's upload:
 *
 *     ref,kind,entry,occurred_at,principal
 *     <one row per event of the month, in occurred_at order>
 *     #signature,ed25519,<host>,<YYYY-MM>,<fingerprint>,<base64 signature>
 *
 * `principal` is filled only while amount sharing is on. The detached
 * Ed25519 signature covers every byte before the signature line, the last
 * row's newline included; the signature line ends with its own newline.
 * Each download writes one audit row.
 */
final class VendorUsageCsv
{
    public const HEADER = 'ref,kind,entry,occurred_at,principal';

    public const NO_KEYS = 'The usage file is signed with this site\'s key, which is made when the feed is first turned on or the first token is issued. Do one of those first.';

    public function __construct(private readonly VendorUsageFeed $feed) {}

    /**
     * @return array{csv: string, filename: string, count: int}
     */
    public function build(string $month, User $by): array
    {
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
        $signature = VendorUsageKeys::sign($setting, $body);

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
}
