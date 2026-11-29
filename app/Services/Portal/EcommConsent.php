<?php

namespace App\Services\Portal;

use App\Models\Borrower;
use App\Models\PortalUser;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The optional consent to receive notices electronically, given or withdrawn
 * by the member in the portal or recorded by staff for a member who tells
 * them at the branch: under the portal account's row lock, one audit row for
 * a change (who, the channel, the terms version a consent was given under)
 * and nothing for the choice already recorded. (Activation and accepting the
 * terms can still set it themselves, as before.)
 *
 * Staff may record a consent only for a current member whose portal account
 * is active and owes no new terms, so the member sees it in the portal and
 * is told; this is checked again under the lock.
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
     * Why staff can't record a consent for this account now, in words, or
     * null when they can: it needs a published text and an active member
     * whose portal account is active and owes no new terms.
     */
    public function branchRefusal(PortalUser $portalUser): ?string
    {
        $member = $portalUser->borrower()->first();

        return match (true) {
            ! $this->hasText() => 'There is no consent text to agree to yet. Publish one in Settings → Member Portal first.',
            $member === null || in_array($member->status, Borrower::FORMER_MEMBER_STATUSES, true) => 'A former member can\'t give consent.',
            $member->status !== 'active' => 'The member isn\'t active, so they can\'t use the portal to see or change this consent.',
            $portalUser->status !== PortalUser::STATUS_ACTIVE => 'The member\'s portal account isn\'t active, so they couldn\'t see or change this consent. Record it once they use the portal.',
            $this->terms->requiredFor($portalUser) => 'The member owes the updated portal terms. Record the consent once they have accepted them.',
            default => null,
        };
    }

    /**
     * Record the choice and return the one now recorded. `$staff` records it
     * for the member (CHANNEL_BRANCH); without it the member does
     * (CHANNEL_PORTAL). A change staff record also tells the member in the
     * portal.
     *
     * @param  array<string, mixed>  $extra  more audit values, such as the staff attestation
     *
     * @throws ValidationException 422 on `consent` when staff record a consent the account can no longer take
     */
    public function change(PortalUser $portalUser, bool $give, ?string $version, string $channel, ?User $staff = null, array $extra = []): bool
    {
        $changed = DB::transaction(function () use ($portalUser, $give, $version, $channel, $staff, $extra): ?bool {
            $locked = PortalUser::query()->lockForUpdate()->findOrFail($portalUser->getKey());

            if ($give && $staff !== null && ($refusal = $this->branchRefusal($locked)) !== null) {
                throw ValidationException::withMessages(['consent' => [$refusal]]);
            }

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
                array_filter(['ecomm_consent' => $give, 'channel' => $channel, 'terms_version' => $give ? $version : null, ...$extra], fn ($value) => $value !== null),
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
