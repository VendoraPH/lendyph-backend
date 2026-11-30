<?php

namespace App\Services\Reminders\Drivers;

use App\Services\Sms\SemaphoreDriver;
use App\Services\Sms\SmsGate;
use Illuminate\Contracts\Foundation\Application;

/**
 * The driver for a channel, from `reminders.drivers.<channel>`: `log`;
 * `semaphore` for SMS, which is SemaphoreDriver only while every SMS gate and
 * the switch of what the text is for are open (SmsGate) and the log driver
 * otherwise; or `fake` in the testing
 * environment only. Any other name, `fake` outside tests and `semaphore` for
 * email included, gets UnavailableDriver.
 */
final class DriverResolver
{
    public function __construct(private readonly Application $container) {}

    /** $use is what an SMS is for (SmsGate::USE_*), which decides the switch it needs. */
    public function for(string $channel, string $use = SmsGate::USE_MEMBER_MESSAGES): ReminderDriver
    {
        $name = (string) config("reminders.drivers.{$channel}", 'log');

        return match (true) {
            $name === 'log' => new LogDriver,
            $name === 'semaphore' && $channel === 'sms' => $this->container->make(SmsGate::class)->open($use) ? $this->container->make(SemaphoreDriver::class) : new LogDriver,
            $name === 'fake' => $this->container->environment('testing') ? $this->container->make(FakeDriver::class) : new UnavailableDriver($name),
            default => new UnavailableDriver($name),
        };
    }
}
