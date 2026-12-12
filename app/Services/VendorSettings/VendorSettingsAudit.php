<?php

namespace App\Services\VendorSettings;

use App\Models\User;
use App\Models\VendorSettingsLink;
use App\Services\AuditLogService;
use Illuminate\Http\Request;

/**
 * The Vendora Settings Link's audit rows (contract §2), all filed on the
 * site's link row:
 * - one per channel request that got past the token and the allow-list, by
 *   actor type `vendor`, with its outcome;
 * - one `vendor_settings_changed` per applied change, by actor type `vendor`,
 *   naming the CRM person;
 * - one per change on the Settings Link section, by its staff user.
 *
 * The caller's address is kept as a keyed hash, as the usage feed keeps its.
 */
final class VendorSettingsAudit
{
    public const REQUEST = 'vendor_settings_request';

    public const CHANGED = 'vendor_settings_changed';

    public const LINK_CHANGED = 'vendor_settings_link_changed';

    public const TOKEN_ISSUED = 'vendor_settings_token_issued';

    public const TOKEN_REVOKED = 'vendor_settings_token_revoked';

    /** One channel request: "Vendora CRM read the settings (200)". */
    public static function request(Request $request, int $status): void
    {
        $what = $request->isMethod('GET') ? 'read the settings' : 'sent settings changes';

        AuditLogService::log(
            self::REQUEST,
            VendorSettingsLink::current(),
            null,
            ['method' => $request->method(), 'status' => $status],
            sprintf('Vendora CRM %s (%d)', $what, $status),
            ipAddress: self::addressHash($request->ip()),
            asVendor: true,
        );
    }

    /**
     * An applied change: "Changed through Vendora CRM by Arvin Edubas: Linda
     * menu hidden; Fee formulas off", old and new values in words.
     *
     * @param  array<string, string>  $old
     * @param  array<string, string>  $new
     * @param  list<string>  $words
     * @param  array{name: string, crm_user_id: int|null}  $actor
     */
    public static function changed(Request $request, array $old, array $new, array $words, array $actor, ?string $reason): void
    {
        AuditLogService::log(
            self::CHANGED,
            VendorSettingsLink::current(),
            $old,
            [...$new, 'changed_by' => $actor, 'reason' => $reason],
            sprintf('Changed through Vendora CRM by %s: %s', $actor['name'], implode('; ', $words)),
            ipAddress: self::addressHash($request->ip()),
            asVendor: true,
        );
    }

    /** A change on the Settings Link section, by its staff user. */
    public static function change(string $action, VendorSettingsLink $link, User $by, ?array $old, ?array $new, string $description): void
    {
        AuditLogService::log($action, $link, $old, $new, $description, userId: (int) $by->getKey());
    }

    /** The caller's address as the rows keep it: "hash:" and 32 hex characters of its HMAC under the app key. */
    public static function addressHash(?string $ip): string
    {
        return 'hash:'.substr(hash_hmac('sha256', 'vendor-settings|'.(string) $ip, (string) config('app.key')), 0, 32);
    }
}
