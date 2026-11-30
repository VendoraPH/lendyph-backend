<?php

namespace App\Services\Reminders\Drivers;

/**
 * Hands one reminder to whatever delivers its channel. The reminders engine
 * talks only to this interface. The drivers are LogDriver, FakeDriver (tests),
 * UnavailableDriver and, for SMS, App\Services\Sms\SemaphoreDriver, which
 * DriverResolver hands out only while every SMS gate is open (SmsGate).
 */
interface ReminderDriver
{
    /**
     * The name stored on the message as its provider.
     */
    public function name(): string;

    /**
     * True for a driver that reaches nobody, so its messages are test messages.
     */
    public function reachesNobody(): bool;

    public function send(OutgoingReminder $reminder): DriverResult;

    /**
     * SMS credits left, or null when the driver does not know.
     */
    public function creditsRemaining(): ?int;
}
