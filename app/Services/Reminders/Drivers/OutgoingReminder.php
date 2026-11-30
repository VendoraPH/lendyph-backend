<?php

namespace App\Services\Reminders\Drivers;

/**
 * One rendered message, as a driver receives it. The body is plain text on
 * both channels: an email driver sends it as `text/plain`, never as HTML, so
 * the member's name and the branch's text are never read as markup.
 *
 * `kind` says what the message is for, which decides the member's consent to
 * electronic notices:
 *
 * - a payment reminder (under the loan agreement) and a security code the
 *   person asked for are outside the consent;
 * - an optional notice goes only to a member who gave it (`memberConsented`,
 *   from PortalUser::acceptsElectronicNotices()); a real driver refuses one
 *   without it.
 *
 * A message that doesn't say what it is counts as an optional notice, so a
 * new sender fails closed. A security code goes by the provider's priority
 * route.
 */
final readonly class OutgoingReminder
{
    public const CONTENT_TYPE = 'text/plain; charset=UTF-8';

    public const KIND_PAYMENT_REMINDER = 'payment_reminder';

    public const KIND_SECURITY_CODE = 'security_code';

    public const KIND_OPTIONAL_NOTICE = 'optional_notice';

    public function __construct(
        public int $messageId,
        public int $queueItemId,
        public string $channel,
        public string $recipient,
        public string $maskedRecipient,
        public ?string $subject,
        public string $body,
        public ?int $smsParts,
        public string $kind = self::KIND_OPTIONAL_NOTICE,
        public bool $memberConsented = false,
    ) {}

    public function contentType(): string
    {
        return self::CONTENT_TYPE;
    }

    /** Whether the member's consent to electronic notices allows sending it. */
    public function consentAllows(): bool
    {
        return $this->kind !== self::KIND_OPTIONAL_NOTICE || $this->memberConsented;
    }
}
