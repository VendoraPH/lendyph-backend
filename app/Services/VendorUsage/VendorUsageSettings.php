<?php

namespace App\Services\VendorUsage;

use App\Models\User;
use App\Models\VendorUsageSetting;
use App\Models\VendorUsageToken;
use App\Services\MenuVisibility\AdministratorOverride;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * Settings → Vendora Billing Link (CRM sales wave S4, contract B): the site's
 * feed and amount-sharing switches, its allow-list and its one usage token.
 *
 * - Every write takes the settings row's lock, so two saves, or two token
 *   issues, can't interleave: at most one token is ever active.
 * - The keys (VendorUsageKeys) are made once, by the first switch-on or the
 *   first token, and never rotated: token rotation leaves every `ref` as it
 *   was.
 * - Each change writes one audit row in words; a save that changes nothing
 *   writes none. The token is returned once, when it is issued.
 */
final class VendorUsageSettings
{
    public const NO_ACTIVE_TOKEN = 'There is no active usage token to revoke.';

    public function __construct(
        private readonly AdministratorOverride $override,
        private readonly VendorUsageFeed $feed,
    ) {}

    /**
     * The settings page's `Settings`.
     *
     * @return array<string, mixed>
     */
    public function present(mixed $accessToken): array
    {
        $setting = VendorUsageSetting::current();
        $token = VendorUsageToken::query()->with('issuer')->latest('id')->first();
        $overrideEndsAt = $this->override->expiresAt($accessToken);

        return [
            'enabled' => (bool) $setting->enabled,
            'amounts_shared' => (bool) $setting->amounts_shared,
            'allowed_ips' => $setting->allowedIps(),
            'token' => $token === null ? null : [
                'active' => $token->revoked_at === null,
                'prefix' => $token->prefix,
                'issued_at' => $token->issued_at?->toJSON(),
                'issued_by' => $token->issuer?->full_name,
                'last_used_at' => $token->last_used_at?->toJSON(),
            ],
            'public_key_fingerprint' => VendorUsageKeys::fingerprint($setting),
            'feed_url' => VendorUsageSite::feedUrl(),
            'override_open' => $overrideEndsAt !== null,
            'override_expires_at' => $overrideEndsAt?->toIso8601String(),
            'first_event_at' => $this->feed->firstEventAt(),
        ];
    }

    /**
     * Save the switches and the allow-list; only the fields sent change.
     *
     * @param  array{enabled?: bool, amounts_shared?: bool, allowed_ips?: list<string>}  $changes
     */
    public function update(array $changes, User $by): VendorUsageSetting
    {
        return DB::transaction(function () use ($changes, $by): VendorUsageSetting {
            $setting = $this->lock();
            $old = [];
            $new = [];
            $words = [];

            if (array_key_exists('enabled', $changes) && (bool) $changes['enabled'] !== (bool) $setting->enabled) {
                [$old['enabled'], $new['enabled']] = [(bool) $setting->enabled, (bool) $changes['enabled']];
                $words[] = $changes['enabled'] ? 'the usage feed turned on' : 'the usage feed turned off';
                $setting->enabled = (bool) $changes['enabled'];

                if ($setting->enabled && $setting->first_enabled_at === null) {
                    $setting->first_enabled_at = now();
                }
            }

            if (array_key_exists('amounts_shared', $changes) && (bool) $changes['amounts_shared'] !== (bool) $setting->amounts_shared) {
                [$old['amounts_shared'], $new['amounts_shared']] = [(bool) $setting->amounts_shared, (bool) $changes['amounts_shared']];
                $words[] = $changes['amounts_shared'] ? 'loan amounts shared with Vendora' : 'loan amounts no longer shared with Vendora';
                $setting->amounts_shared = (bool) $changes['amounts_shared'];
            }

            if (array_key_exists('allowed_ips', $changes)) {
                $before = $setting->allowedIps();
                $after = array_values($changes['allowed_ips']);

                if ($before !== $after) {
                    [$old['allowed_ips'], $new['allowed_ips']] = [$before, $after];
                    $words[] = $after === []
                        ? 'the allowed addresses cleared, so any address may read the feed'
                        : 'the allowed addresses set to '.implode(', ', $after);
                    $setting->allowed_ips = $after;
                }
            }

            if ($words === []) {
                return $setting;
            }

            if ($setting->enabled && $this->makeKeys($setting)) {
                $words[] = 'the site\'s reference and signing keys made';
            }

            $setting->updated_by = (int) $by->getKey();
            $setting->save();

            VendorUsageAudit::change(
                VendorUsageAudit::CHANGED,
                $setting,
                $by,
                $old,
                $new,
                'Vendora Billing Link changed: '.implode('; ', $words).'.',
            );

            return $setting;
        });
    }

    /**
     * Issue a new token, revoking any active one in the same step.
     *
     * @return string the token, never readable again
     */
    public function issueToken(User $by): string
    {
        return DB::transaction(function () use ($by): string {
            $setting = $this->lock();
            $madeKeys = $this->makeKeys($setting);

            if ($madeKeys) {
                $setting->updated_by = (int) $by->getKey();
                $setting->save();
            }

            $revoked = $this->revokeActive($by);

            $plain = 'vu_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $token = VendorUsageToken::query()->create([
                'token_hash' => VendorUsageToken::hashToken($plain),
                'prefix' => substr($plain, 0, 7),
                'issued_by' => (int) $by->getKey(),
                'issued_at' => now(),
            ]);

            $words = sprintf('Vendora Billing Link token %s issued', $token->prefix);

            if ($revoked !== []) {
                $words .= sprintf('; %s revoked', implode(', ', $revoked));
            }

            if ($madeKeys) {
                $words .= '; the site\'s reference and signing keys made';
            }

            VendorUsageAudit::change(
                VendorUsageAudit::TOKEN_ISSUED,
                $setting,
                $by,
                $revoked === [] ? null : ['active_token' => $revoked],
                ['active_token' => $token->prefix],
                $words.'.',
            );

            return $plain;
        });
    }

    /** Revoke the active token: the feed refuses it at once. */
    public function revokeToken(User $by): void
    {
        DB::transaction(function () use ($by): void {
            $setting = $this->lock();
            $revoked = $this->revokeActive($by);

            if ($revoked === []) {
                throw new HttpResponseException(response()->json(['message' => self::NO_ACTIVE_TOKEN], 409));
            }

            VendorUsageAudit::change(
                VendorUsageAudit::TOKEN_REVOKED,
                $setting,
                $by,
                ['active_token' => $revoked],
                ['active_token' => null],
                sprintf('Vendora Billing Link token %s revoked.', implode(', ', $revoked)),
            );
        });
    }

    /** The settings row, made when missing, under its lock. */
    private function lock(): VendorUsageSetting
    {
        VendorUsageSetting::current();

        return VendorUsageSetting::query()->whereKey(VendorUsageSetting::ROW_ID)->lockForUpdate()->firstOrFail();
    }

    /** Make the keys when the row has none yet; whether it made them. */
    private function makeKeys(VendorUsageSetting $setting): bool
    {
        if ($setting->hasKeys()) {
            return false;
        }

        VendorUsageKeys::ensure($setting);

        return true;
    }

    /**
     * Revoke every active token (at most one).
     *
     * @return list<string> the revoked tokens' prefixes
     */
    private function revokeActive(User $by): array
    {
        $active = VendorUsageToken::query()->active()->orderBy('id')->get();

        foreach ($active as $token) {
            $token->forceFill(['revoked_at' => now(), 'revoked_by' => (int) $by->getKey()])->save();
        }

        return $active->pluck('prefix')->all();
    }
}
