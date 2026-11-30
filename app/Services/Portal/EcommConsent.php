<?php

namespace App\Services\Portal;

use App\Models\Borrower;
use App\Models\PortalUser;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The optional consent to receive notices electronically. It belongs to the
 * member (`borrowers.ecomm_consent_at`), whether or not they use the Member
 * Portal: given or withdrawn by the member in the portal (on activation, on
 * the updated terms or on their profile), or recorded by staff for a member
 * who tells them at the branch. Every reader asks
 * Borrower::acceptsElectronicNotices().
 *
 * This is the one writer: under the member's row lock, one audit row on the
 * member for a change (who: the member in the portal, or the staff member;
 * the channel; the terms version a consent was given under; when, as the
 * row's time) and nothing for the choice already recorded. A change staff
 * record is told to the member in the portal when they use it.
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

    /** The current consent text's version, or null while none is published. */
    public function version(): ?string
    {
        return $this->hasText() ? $this->terms->current()?->version : null;
    }

    /**
     * Why a consent can't be given for this member now, in words, or null
     * when it can: it needs a published text and an active member.
     */
    public function refusal(Borrower $member): ?string
    {
        return match (true) {
            ! $this->hasText() => 'There is no consent text to agree to yet. Publish one in Settings → Member Portal first.',
            in_array($member->status, Borrower::FORMER_MEMBER_STATUSES, true) => 'A former member can\'t give consent.',
            $member->status !== 'active' => 'The member isn\'t active, so a consent can\'t be recorded for them now.',
            default => null,
        };
    }

    /**
     * Record the choice and return the one now recorded. `$staff` records it
     * at the branch; `$byMember` is the member's own portal account. A
     * consent is checked again (refusal()) under the lock.
     *
     * @param  array<string, mixed>  $extra  more audit values, such as the staff attestation
     *
     * @throws ValidationException 422 on `consent` when the member can't give one now
     */
    public function change(Borrower $member, bool $give, ?string $version, string $channel, ?User $staff = null, ?PortalUser $byMember = null, array $extra = []): bool
    {
        $changed = DB::transaction(function () use ($member, $give, $version, $channel, $staff, $byMember, $extra): ?bool {
            /** @var Borrower $locked */
            $locked = Borrower::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($member->getKey());

            if ($give && ($refusal = $this->refusal($locked)) !== null) {
                throw ValidationException::withMessages(['consent' => [$refusal]]);
            }

            // The stored choice, so a withdrawal also clears one a former
            // member still holds from before.
            $had = $locked->ecomm_consent_at !== null;

            if ($had === $give) {
                return null;
            }

            // A plain update: the audit row below is the record, not a model event's.
            Borrower::query()->withoutGlobalScopes()->whereKey($locked->getKey())->update(['ecomm_consent_at' => $give ? now() : null]);

            $who = $staff === null ? 'Member' : 'Staff recorded that the member';
            $what = $give ? 'agreed to receive notices electronically' : 'withdrew their consent to receive notices electronically';

            AuditLogService::log(
                $give ? 'ecomm_consent_given' : 'ecomm_consent_withdrawn',
                $locked,
                ['ecomm_consent' => $had],
                array_filter(['ecomm_consent' => $give, 'channel' => $channel, 'terms_version' => $give ? $version : null, ...$extra], fn ($value) => $value !== null),
                "{$who} {$what}, ".self::CHANNEL_WORDS[$channel],
                userId: $staff?->getKey(),
                member: $staff === null ? $byMember : null,
            );

            return $give;
        });

        if ($changed !== null && $staff !== null) {
            $portalUser = PortalUser::query()->where('borrower_id', $member->getKey())->first();

            if ($portalUser !== null) {
                $this->notices->consentRecordedByBranch($portalUser, $changed);
            }
        }

        $member->setAttribute('ecomm_consent_at', Borrower::query()->withoutGlobalScopes()->whereKey($member->getKey())->value('ecomm_consent_at'));

        return $changed ?? $give;
    }
}
