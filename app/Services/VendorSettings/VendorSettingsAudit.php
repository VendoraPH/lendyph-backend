<?php

namespace App\Services\VendorSettings;

use App\Services\AuditLogService;
use Illuminate\Http\Request;

/**
 * The Vendora Settings Link's audit rows (contract §8), all by actor type
 * `vendor`, with no record attached (they file under System):
 * - one per signed channel request, with the CRM key and the outcome;
 * - one per refused request that carried signing headers, with why;
 * - one `vendor_settings_changed` per applied change, naming the CRM person,
 *   its old and new values keyed by each setting's label in words.
 *
 * The caller's address is kept as a keyed hash, as the usage feed keeps its.
 */
final class VendorSettingsAudit
{
    public const REQUEST = 'vendor_settings_request';

    public const REFUSED = 'vendor_settings_refused';

    public const CHANGED = 'vendor_settings_changed';

    /** One signed request: "Vendora CRM read the settings (200)". */
    public static function request(Request $request, string $keyId, int $status): void
    {
        $what = $request->isMethod('GET') ? 'read the settings' : 'sent settings changes';

        AuditLogService::log(
            self::REQUEST,
            null,
            null,
            ['method' => $request->method(), 'status' => $status, 'key' => $keyId],
            sprintf('Vendora CRM %s (%d)', $what, $status),
            ipAddress: self::addressHash($request->ip()),
            asVendor: true,
        );
    }

    /** A refused signed request: "A settings request was refused: its nonce was already used". */
    public static function refused(Request $request, string $result, ?string $keyId): void
    {
        AuditLogService::log(
            self::REFUSED,
            null,
            null,
            ['method' => $request->method(), 'reason' => $result, 'key' => $keyId],
            'A settings request was refused: '.(VendorCrmSignature::WORDS[$result] ?? $result),
            ipAddress: self::addressHash($request->ip()),
            asVendor: true,
        );
    }

    /**
     * An applied change: "Changed through Vendora CRM by Arvin Edubas: Linda
     * menu hidden; Fee formulas off". Old and new values are keyed by each
     * setting's label in words ("Savings menu", "Fee formulas", "Linda:
     * Model"); `changed_by` is the CRM person's name.
     *
     * @param  array<string, string>  $old
     * @param  array<string, string>  $new
     * @param  list<string>  $words
     */
    public static function changed(Request $request, array $old, array $new, array $words, string $actor, ?string $reason): void
    {
        AuditLogService::log(
            self::CHANGED,
            null,
            $old,
            [...$new, 'changed_by' => $actor, 'reason' => $reason],
            sprintf('Changed through Vendora CRM by %s: %s', $actor, implode('; ', $words)),
            ipAddress: self::addressHash($request->ip()),
            asVendor: true,
        );
    }

    /** The caller's address as the rows keep it: "hash:" and 32 hex characters of its HMAC under the app key. */
    public static function addressHash(?string $ip): string
    {
        return 'hash:'.substr(hash_hmac('sha256', 'vendor-settings|'.(string) $ip, (string) config('app.key')), 0, 32);
    }
}
