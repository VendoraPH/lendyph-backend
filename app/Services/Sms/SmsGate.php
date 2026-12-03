<?php

namespace App\Services\Sms;

use App\Models\OriginationSetting;
use App\Models\ReminderSetting;
use App\Services\LoanOrigination\OriginationSwitch;
use App\Services\Reminders\AllowList;
use Illuminate\Contracts\Foundation\Application;

/**
 * Whether a real text may leave the server (config/sms.php). The SMS gates
 * must all be open:
 *
 * - `driver`: SMS_DRIVER is `semaphore`;
 * - `api_key`: SEMAPHORE_API_KEY is set (only ever read as set or not here);
 * - `approved`: SMS_LIVE_SENDING_APPROVED, the owner's sign-off;
 *
 * and then the switch of what the text is for:
 *
 * - members' texts (USE_MEMBER_MESSAGES: reminders, payment confirmations,
 *   portal codes, notices): the cooperative's own reminders switch;
 * - loan applicants' codes (USE_APPLICANT_CODES): loan origination switched
 *   on (LOAN_ORIGINATION_ENABLED and the cooperative's Online applications
 *   setting), never the reminders switch.
 *
 * With any closed, DriverResolver hands out the log driver, so texts are
 * logged and nothing is sent. A text, an applicant's code included, also
 * reaches only a number on the staff allow-list (REMINDERS_ALLOW_LIST),
 * whatever REMINDERS_ALLOW_ALL_RECIPIENTS says, unless the deployment is
 * production and SMS_ALLOW_ANY_RECIPIENT is on (the portfolio demo runs as
 * production, so APP_ENV alone isn't enough). A staff account's own number
 * counts only for the test-code mode, whose codes are shown, never sent.
 */
class SmsGate
{
    public const USE_MEMBER_MESSAGES = 'member_messages';

    public const USE_APPLICANT_CODES = 'applicant_codes';

    public const STATE_ON = 'on';

    public const STATE_OFF = 'off';

    public const STATE_KEY_MISSING = 'key_missing';

    public const LABELS = [
        self::STATE_ON => 'Live sending: on',
        self::STATE_OFF => 'Live sending: off (waiting for sign-off)',
        self::STATE_KEY_MISSING => 'Live sending: key missing',
    ];

    public const PRODUCTION_REFUSAL = 'SMS_LIVE_SENDING_APPROVED is on but SEMAPHORE_API_KEY is empty. Set the key, or turn SMS_LIVE_SENDING_APPROVED off, before deploying.';

    public function __construct(
        private readonly Application $app,
        private readonly AllowList $allowList,
    ) {}

    /**
     * Each gate, open (true) or closed: the SMS gates, then each use's switch.
     *
     * @return array{driver: bool, api_key: bool, approved: bool, cooperative_switch: bool, origination_switch: bool}
     */
    public function states(): array
    {
        return [
            ...$this->smsGates(),
            'cooperative_switch' => $this->cooperativeSwitchOn(),
            'origination_switch' => $this->originationSwitchOn(),
        ];
    }

    /** Whether a text for $use may leave the server: every SMS gate and that use's switch. */
    public function open(string $use = self::USE_MEMBER_MESSAGES): bool
    {
        if (in_array(false, $this->smsGates(), true)) {
            return false;
        }

        return $use === self::USE_APPLICANT_CODES ? $this->originationSwitchOn() : $this->cooperativeSwitchOn();
    }

    /** @return array{driver: bool, api_key: bool, approved: bool} */
    private function smsGates(): array
    {
        return ['driver' => $this->driverIsSemaphore(), 'api_key' => $this->hasKey(), 'approved' => $this->approved()];
    }

    /**
     * The deployment's live sending as the reminder settings screen shows it.
     * The cooperative's own switch is shown there on its own.
     *
     * @return array{state: string, label: string}
     */
    public function liveSending(): array
    {
        $state = match (true) {
            $this->approved() && ! $this->hasKey() => self::STATE_KEY_MISSING,
            $this->approved() && $this->driverIsSemaphore() => self::STATE_ON,
            default => self::STATE_OFF,
        };

        return ['state' => $state, 'label' => self::LABELS[$state]];
    }

    /** Whether a real text may go to $number (639XXXXXXXXX): a number on the staff allow-list, or any number on a production site that allows it. */
    public function mayReach(string $number): bool
    {
        return $this->reachesAnyNumber() || $this->allowList->listed('sms', $number);
    }

    public function reachesAnyNumber(): bool
    {
        return $this->app->environment('production') && config('sms.allow_any_recipient') === true;
    }

    /** The refusal to boot with, or null: production with the sign-off on and no key. */
    public function bootRefusal(): ?string
    {
        return $this->app->environment('production') && $this->approved() && ! $this->hasKey() ? self::PRODUCTION_REFUSAL : null;
    }

    public function driverIsSemaphore(): bool
    {
        return config('reminders.drivers.sms') === 'semaphore';
    }

    public function hasKey(): bool
    {
        return trim((string) config('sms.semaphore.api_key', '')) !== '';
    }

    public function approved(): bool
    {
        return config('sms.live_sending_approved') === true;
    }

    public function cooperativeSwitchOn(): bool
    {
        return (bool) ReminderSetting::current()->enabled;
    }

    public function originationSwitchOn(): bool
    {
        return $this->app->make(OriginationSwitch::class)->enabled() && (bool) OriginationSetting::current()->online_applications_enabled;
    }
}
