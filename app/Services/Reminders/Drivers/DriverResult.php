<?php

namespace App\Services\Reminders\Drivers;

/**
 * What a driver says happened to one hand-over.
 *
 * - sent: accepted.
 * - temporary failure: try again after the retry delay, up to the attempt limit.
 *   Only for a hand-over that certainly sent nothing.
 * - permanent failure: never retried; the contact is flagged (invalid number,
 *   bounced or blocked address).
 * - not retried: never retried and the contact is untouched, because the text
 *   may already have gone out (a provider that didn't answer) or the fault is
 *   not the contact's (a refused key, no consent, not on the allow-list).
 * - not set up: no driver can send this channel; never retried, contact untouched.
 *
 * `providerStatus` is the provider's own word for the message (Semaphore's
 * "queued" or "pending"; "logged" for the log driver), kept on the message row.
 * `mayHaveSent` marks a not-retried failure where the text may still have gone
 * out (no answer, a provider error, an unreadable answer), so a daily cap keeps
 * counting it.
 */
final readonly class DriverResult
{
    public const SENT = 'sent';

    public const TEMPORARY = 'temporary';

    public const PERMANENT = 'permanent';

    public const NOT_RETRIED = 'not_retried';

    public const NOT_SET_UP = 'not_set_up';

    private function __construct(
        public string $outcome,
        public ?string $reference = null,
        public ?string $reasonCode = null,
        public ?string $reason = null,
        public ?float $cost = null,
        public string $deliveryStatus = 'sent',
        public ?string $providerStatus = null,
        public bool $mayHaveSent = false,
    ) {}

    public static function sent(?string $reference = null, ?float $cost = null, ?string $providerStatus = null): self
    {
        return new self(self::SENT, $reference, cost: $cost, providerStatus: $providerStatus);
    }

    public static function temporaryFailure(string $reasonCode, string $reason): self
    {
        return new self(self::TEMPORARY, reasonCode: $reasonCode, reason: $reason, deliveryStatus: 'failed');
    }

    /**
     * @param  'failed'|'rejected'|'bounced'  $deliveryStatus
     */
    public static function permanentFailure(string $reasonCode, string $reason, string $deliveryStatus = 'failed'): self
    {
        return new self(self::PERMANENT, reasonCode: $reasonCode, reason: $reason, deliveryStatus: $deliveryStatus);
    }

    public static function notRetried(string $reasonCode, string $reason, ?string $reference = null, ?string $providerStatus = null, bool $mayHaveSent = false): self
    {
        return new self(self::NOT_RETRIED, $reference, $reasonCode, $reason, deliveryStatus: 'failed', providerStatus: $providerStatus, mayHaveSent: $mayHaveSent);
    }

    /** Whether the text was, or may have been, handed to someone. */
    public function mayHaveReachedSomeone(): bool
    {
        return $this->outcome === self::SENT || $this->mayHaveSent;
    }

    public static function notSetUp(): self
    {
        return new self(self::NOT_SET_UP, reasonCode: 'not_set_up', reason: 'Sending is not set up', deliveryStatus: 'failed');
    }
}
