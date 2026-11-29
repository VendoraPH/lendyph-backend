<?php

namespace App\Services\Portal;

use App\Models\PortalUser;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;

/**
 * The optional consent to receive notices electronically, given or withdrawn
 * by the member in the portal or recorded by staff for a member who tells
 * them at the branch. One place writes it: under the portal account's row
 * lock, one audit row for a change (who, the channel, the terms version a
 * consent was given under) and nothing for the choice already recorded.
 */
final class EcommConsent
{
    public const CHANNEL_PORTAL = 'portal';

    public const CHANNEL_BRANCH = 'branch';

    /** The channel in words, for the audit row. */
    private const CHANNEL_WORDS = [self::CHANNEL_PORTAL => 'in the Member Portal', self::CHANNEL_BRANCH => 'at the branch'];

    public function __construct(
        private readonly PortalTerms $terms,
        private readonly PortalNotices $notices,
    ) {}

    /** Whether the current terms carry a consent text a member can agree to. */
    public function hasText(): bool
    {
        return trim((string) $this->terms->current()?->consent_body) !== '';
    }

    /**
     * Record the choice and return the one now recorded. `$staff` records it
     * for the member (CHANNEL_BRANCH); without it the member does
     * (CHANNEL_PORTAL). A change staff record also tells the member in the
     * portal.
     */
    public function change(PortalUser $portalUser, bool $give, ?string $version, string $channel, ?User $staff = null): bool
    {
        $changed = DB::transaction(function () use ($portalUser, $give, $version, $channel, $staff): ?bool {
            $locked = PortalUser::query()->lockForUpdate()->findOrFail($portalUser->getKey());
            $had = $locked->acceptsElectronicNotices();

            if ($had === $give) {
                return null;
            }

            $locked->forceFill(['ecomm_consent_at' => $give ? now() : null])->save();

            $who = $staff === null ? 'Member' : 'Staff recorded that the member';
            $what = $give ? 'agreed to receive notices electronically' : 'withdrew their consent to receive notices electronically';

            AuditLogService::log(
                $give ? 'portal_ecomm_consent_given' : 'portal_ecomm_consent_withdrawn',
                $locked,
                ['ecomm_consent' => $had],
                array_filter(['ecomm_consent' => $give, 'channel' => $channel, 'terms_version' => $give ? $version : null], fn ($value) => $value !== null),
                "{$who} {$what}, ".self::CHANNEL_WORDS[$channel],
                userId: $staff?->getKey(),
                member: $staff === null ? $locked : null,
            );

            return $give;
        });

        if ($changed !== null && $staff !== null) {
            $this->notices->consentRecordedByBranch($portalUser, $changed);
        }

        return $changed ?? $give;
    }
}
