<?php

namespace App\Services\Reminders\Api;

use App\Models\ReminderRule;
use App\Services\Reminders\Drivers\DriverResolver;

/**
 * Whether messages are only logged (`test_mode`), by the dispatcher's own
 * rule for each message (ReminderDispatcher::stageMessage): live sending is
 * off, or the channel's driver reaches nobody. For one channel, that channel;
 * for the deployment, only when every channel is logged, so the screens never
 * say "nothing is sent" while one channel really sends. Never read from the
 * provider saved in the settings: saving a provider changes no driver.
 */
final class DeploymentMode
{
    public function __construct(private readonly DriverResolver $drivers) {}

    public function testMode(?string $channel = null): bool
    {
        if (config('reminders.live_sending') !== true) {
            return true;
        }

        foreach ($channel === null ? ReminderRule::CHANNELS : [$channel] as $one) {
            if (! $this->drivers->for($one)->reachesNobody()) {
                return false;
            }
        }

        return true;
    }
}
