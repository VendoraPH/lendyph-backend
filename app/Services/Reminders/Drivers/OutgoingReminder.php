<?php

namespace App\Services\Reminders\Drivers;

/**
 * One rendered message, as a driver receives it. The body is plain text on
 * both channels: an email driver sends it as `text/plain`, never as HTML, so
 * the member's name and the branch's text are never read as markup.
 *
 * `kind` says what the message is for, which decides the member's consent to
 * electronic notices (it governs optional notices only):
 *
 * - transactional messages are outside the consent and go to every member
 *   once the gates are open: payment reminders and payment confirmations
 *   (KIND_TRANSACTIONAL), a member's security code (KIND_SECURITY_CODE) and a
 *   loan applicant's code (KIND_APPLICATION_CODE);
 * - an optional notice goes only to a member who gave the consent
 *   (`memberConsented`, from Borrower::acceptsElectronicNotices()); a real
 *   driver refuses one without it.
 *
 * A message that doesn't say what it is counts as an optional notice, so a
 * new sender fails closed. Codes go by the provider's priority route, and an
 * applicant's code passes loan origination's gates instead of the reminders
 * switch (SmsGate::USE_APPLICANT_CODES).
 */
final readonly class OutgoingReminder
{
    public const CONTENT_TYPE = 'text/plain; charset=UTF-8';

    public const KIND_TRANSACTIONAL = 'transactional';

    public const KIND_SECURITY_CODE = 'security_code';

    public const KIND_APPLICATION_CODE = 'application_code';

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

    public function isCode(): bool
    {
        return in_array($this->kind, [self::KIND_SECURITY_CODE, self::KIND_APPLICATION_CODE], true);
    }

    /** Whether the member's consent to electronic notices allows sending it: a transactional kind, or a consented message of any other kind. */
    public function consentAllows(): bool
    {
        return in_array($this->kind, [self::KIND_TRANSACTIONAL, self::KIND_SECURITY_CODE, self::KIND_APPLICATION_CODE], true) || $this->memberConsented;
    }
}
