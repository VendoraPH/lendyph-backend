<?php

namespace App\Services\VendorSettings;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\VendorSettingsLink;
use App\Models\VendorSettingsToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Settings → Vendora Link → Settings Link (contract §6): the site's switch,
 * its allow-list and its one settings token.
 *
 * - Every write takes the link row's lock, so two saves or two token issues
 *   can't interleave: at most one token is ever active.
 * - Each change writes one audit row in words; a save that changes nothing
 *   writes none. The token is returned once, when it is issued.
 */
final class VendorSettingsLinks
{
    /** How many of the latest changes made through Vendora CRM the section lists. */
    public const RECENT_CHANGES = 10;

    /**
     * The section's body: `{enabled, allowed_ips, token, recent_changes}`.
     *
     * @return array<string, mixed>
     */
    public function present(): array
    {
        $link = VendorSettingsLink::peek();
        $token = VendorSettingsToken::query()->active()->with('creator')->latest('id')->first();

        return [
            'enabled' => (bool) $link?->enabled,
            'allowed_ips' => $link?->allowedIps() ?? [],
            'token' => $token === null ? null : [
                'hint' => $token->hint,
                'created_at' => $token->created_at?->toIso8601String(),
                'created_by' => $token->creator === null ? null : ['name' => (string) $token->creator->full_name],
                'last_used_at' => $token->last_used_at?->toIso8601String(),
            ],
            'recent_changes' => AuditLog::query()
                ->where('action', VendorSettingsAudit::CHANGED)
                ->where('auditable_type', (new VendorSettingsLink)->getMorphClass())
                ->orderByDesc('id')
                ->limit(self::RECENT_CHANGES)
                ->get(['created_at', 'description'])
                ->map(fn (AuditLog $log): array => ['at' => $log->created_at?->toIso8601String(), 'description' => (string) $log->description])
                ->all(),
        ];
    }

    /**
     * Save the switch and the allow-list; only the fields sent change.
     *
     * @param  array{enabled?: bool, allowed_ips?: list<string>}  $changes
     */
    public function update(array $changes, User $by): void
    {
        DB::transaction(function () use ($changes, $by): void {
            $link = $this->lock();
            $old = [];
            $new = [];
            $words = [];

            if (array_key_exists('enabled', $changes) && (bool) $changes['enabled'] !== (bool) $link->enabled) {
                [$old['enabled'], $new['enabled']] = [(bool) $link->enabled, (bool) $changes['enabled']];
                $words[] = $changes['enabled'] ? 'the settings link turned on' : 'the settings link turned off';
                $link->enabled = (bool) $changes['enabled'];
            }

            if (array_key_exists('allowed_ips', $changes)) {
                $before = $link->allowedIps();
                $after = array_values($changes['allowed_ips']);

                if ($before !== $after) {
                    [$old['allowed_ips'], $new['allowed_ips']] = [$before, $after];
                    $words[] = $after === []
                        ? 'the allowed addresses cleared, so any address may use the settings link'
                        : 'the allowed addresses set to '.implode(', ', $after);
                    $link->allowed_ips = $after;
                }
            }

            if ($words === []) {
                return;
            }

            $link->updated_by = (int) $by->getKey();
            $link->save();

            VendorSettingsAudit::change(VendorSettingsAudit::LINK_CHANGED, $link, $by, $old, $new, 'Vendora Settings Link changed: '.implode('; ', $words).'.');
        });
    }

    /**
     * Issue a new token, revoking any active one in the same step.
     *
     * @return array{token: string, hint: string} the token, never readable again
     */
    public function issueToken(User $by): array
    {
        return DB::transaction(function () use ($by): array {
            $link = $this->lock();
            $revoked = $this->revokeActive($by);

            $plain = 'vs_'.Str::random(43);
            $token = VendorSettingsToken::query()->create([
                'token_hash' => VendorSettingsToken::hashToken($plain),
                'hint' => VendorSettingsToken::hintOf($plain),
                'created_by' => (int) $by->getKey(),
                'created_at' => now(),
            ]);

            $words = sprintf('Vendora Settings Link token %s issued', $token->hint);

            if ($revoked !== []) {
                $words .= sprintf('; %s revoked', implode(', ', $revoked));
            }

            VendorSettingsAudit::change(
                VendorSettingsAudit::TOKEN_ISSUED,
                $link,
                $by,
                $revoked === [] ? null : ['active_token' => $revoked],
                ['active_token' => $token->hint],
                $words.'.',
            );

            return ['token' => $plain, 'hint' => $token->hint];
        });
    }

    /** Revoke the active token, if any: the channel refuses it at once. */
    public function revokeToken(User $by): void
    {
        DB::transaction(function () use ($by): void {
            $link = $this->lock();
            $revoked = $this->revokeActive($by);

            if ($revoked === []) {
                return;
            }

            VendorSettingsAudit::change(
                VendorSettingsAudit::TOKEN_REVOKED,
                $link,
                $by,
                ['active_token' => $revoked],
                ['active_token' => null],
                sprintf('Vendora Settings Link token %s revoked.', implode(', ', $revoked)),
            );
        });
    }

    /** The link row, made when missing, under its lock. */
    private function lock(): VendorSettingsLink
    {
        VendorSettingsLink::current();

        return VendorSettingsLink::query()->whereKey(VendorSettingsLink::ROW_ID)->lockForUpdate()->firstOrFail();
    }

    /**
     * Revoke every active token (at most one).
     *
     * @return list<string> the revoked tokens' hints
     */
    private function revokeActive(User $by): array
    {
        $active = VendorSettingsToken::query()->active()->orderBy('id')->get();

        foreach ($active as $token) {
            $token->forceFill(['revoked_at' => now(), 'revoked_by' => (int) $by->getKey()])->save();
        }

        return $active->pluck('hint')->all();
    }
}
