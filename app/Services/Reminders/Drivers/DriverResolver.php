<?php

namespace App\Services\Reminders\Drivers;

use App\Services\Sms\SemaphoreDriver;
use App\Services\Sms\SmsGate;
use Illuminate\Contracts\Foundation\Application;

/**
 * The driver for a channel, from `reminders.drivers.<channel>`: `log`;
 * `semaphore` for SMS, which is SemaphoreDriver only while every SMS gate is
 * open (SmsGate) and the log driver otherwise; or `fake` in the testing
 * environment only. Any other name, `fake` outside tests and `semaphore` for
 * email included, gets UnavailableDriver.
 */
final class DriverResolver
{
    public function __construct(private readonly Application $container) {}

    public function for(string $channel): ReminderDriver
    {
        $name = (string) config("reminders.drivers.{$channel}", 'log');

        return match (true) {
            $name === 'log' => new LogDriver,
            $name === 'semaphore' && $channel === 'sms' => $this->container->make(SmsGate::class)->open() ? $this->container->make(SemaphoreDriver::class) : new LogDriver,
            $name === 'fake' => $this->container->environment('testing') ? $this->container->make(FakeDriver::class) : new UnavailableDriver($name),
            default => new UnavailableDriver($name),
        };
    }
}
