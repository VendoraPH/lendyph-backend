<?php

namespace App\Services\Sms;

use App\Models\ReminderSetting;
use App\Services\Reminders\AllowList;
use Illuminate\Contracts\Foundation\Application;

/**
 * Whether a real text may leave the server (config/sms.php). Every gate must
 * be open:
 *
 * - `driver`: SMS_DRIVER is `semaphore`;
 * - `api_key`: SEMAPHORE_API_KEY is set (only ever read as set or not here);
 * - `approved`: SMS_LIVE_SENDING_APPROVED, the owner's sign-off;
 * - `cooperative_switch`: the cooperative's own reminders switch.
 *
 * With any closed, DriverResolver hands out the log driver, so texts are
 * logged and nothing is sent. A text also reaches only a number on the staff
 * allow-list, whatever REMINDERS_ALLOW_ALL_RECIPIENTS says, unless the
 * deployment is production and SMS_ALLOW_ANY_RECIPIENT is on (the portfolio
 * demo runs as production, so APP_ENV alone isn't enough).
 */
class SmsGate
{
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
     * Each gate, open (true) or closed.
     *
     * @return array{driver: bool, api_key: bool, approved: bool, cooperative_switch: bool}
     */
    public function states(): array
    {
        return [
            'driver' => $this->driverIsSemaphore(),
            'api_key' => $this->hasKey(),
            'approved' => $this->approved(),
            'cooperative_switch' => $this->cooperativeSwitchOn(),
        ];
    }

    public function open(): bool
    {
        return ! in_array(false, $this->states(), true);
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

    /** Whether a real text may go to $number (639XXXXXXXXX): a listed staff number, or any number on a production site that allows it. */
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
}
