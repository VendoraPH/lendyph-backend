<?php

namespace App\Services\VendorUsage;

use App\Models\User;
use App\Models\VendorUsageSetting;
use App\Services\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The Vendora Billing Link's audit rows (CRM sales wave S4, S4-L9): one per
 * feed read that answered 200, by actor type `vendor`, and one per change on
 * the settings page, by its staff user. All are filed on the site's settings
 * row, so the settings page's pull log reads them back.
 */
final class VendorUsageAudit
{
    public const READ = 'vendor_usage_read';

    public const CHANGED = 'vendor_usage_settings_changed';

    public const TOKEN_ISSUED = 'vendor_usage_token_issued';

    public const TOKEN_REVOKED = 'vendor_usage_token_revoked';

    public const EXPORTED = 'vendor_usage_exported';

    public const ENDPOINT_EVENTS = 'events';

    public const ENDPOINT_TOTALS = 'daily-totals';

    public const ENDPOINT_KEY = 'key';

    /**
     * One feed read: "Vendora usage read: 142 events, Dec 1–31, 2026", the
     * window as dates (Manila), and a keyed hash of the caller's address in
     * place of the address.
     */
    public static function read(Request $request, VendorUsageSetting $setting, string $endpoint, ?int $count, ?string $from, ?string $to): void
    {
        $range = self::range($from, $to);

        $description = match ($endpoint) {
            self::ENDPOINT_EVENTS => sprintf('Vendora usage read: %d %s', (int) $count, $count === 1 ? 'event' : 'events').($range === null ? '' : ', '.$range),
            self::ENDPOINT_TOTALS => 'Vendora usage totals read'.($range === null ? '' : ': '.$range),
            default => 'Vendora usage key read',
        };

        AuditLogService::log(
            self::READ,
            $setting,
            null,
            [
                'endpoint' => $endpoint,
                'count' => $count,
                'window_from' => $from,
                'window_to' => $to,
                'amounts_shared' => (bool) $setting->amounts_shared,
            ],
            $description,
            ipAddress: self::addressHash($request->ip()),
            asSystem: true,
            asVendor: true,
        );
    }

    /** A change on the settings page, by its staff user. */
    public static function change(string $action, VendorUsageSetting $setting, User $by, ?array $old, ?array $new, string $description): void
    {
        AuditLogService::log($action, $setting, $old, $new, $description, userId: (int) $by->getKey());
    }

    /**
     * The caller's address as the row keeps it: "hash:" and the first 32 hex
     * characters of its HMAC-SHA256 under the app key, as receipt share link
     * views keep theirs. The same address gives the same hash; the address
     * can't be read back.
     */
    public static function addressHash(?string $ip): string
    {
        return 'hash:'.substr(hash_hmac('sha256', 'vendor-usage-read|'.(string) $ip, (string) config('app.key')), 0, 32);
    }

    /**
     * Two dates (Y-m-d) in words: "Dec 1–31, 2026", "Nov 28 – Dec 3, 2026",
     * "Dec 28, 2026 – Jan 3, 2027", "Dec 10, 2026", "from Dec 1, 2026",
     * "until Dec 31, 2026", or null when neither is known.
     */
    public static function range(?string $from, ?string $to): ?string
    {
        $start = $from === null ? null : Carbon::createFromFormat('!Y-m-d', $from);
        $end = $to === null ? null : Carbon::createFromFormat('!Y-m-d', $to);

        return match (true) {
            $start === null && $end === null => null,
            $end === null => 'from '.$start->format('M j, Y'),
            $start === null => 'until '.$end->format('M j, Y'),
            $start->isSameDay($end) => $start->format('M j, Y'),
            $start->isSameMonth($end) => $start->format('M j').'–'.$end->format('j, Y'),
            $start->isSameYear($end) => $start->format('M j').' – '.$end->format('M j, Y'),
            default => $start->format('M j, Y').' – '.$end->format('M j, Y'),
        };
    }
}
