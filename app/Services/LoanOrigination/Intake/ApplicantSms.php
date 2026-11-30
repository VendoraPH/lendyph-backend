<?php

namespace App\Services\LoanOrigination\Intake;

use App\Services\Reminders\AllowList;
use App\Services\Reminders\Drivers\DriverResolver;
use App\Services\Reminders\Drivers\ReminderDriver;

/**
 * How an applicant's code is texted (origination decision 6): through the
 * reminder SMS driver, and only to a number the reminders allow-list permits,
 * as the portal's OTP is. A code reaches someone only through Semaphore with
 * every SMS gate open (SmsGate: the driver, the key, the owner's sign-off and
 * the cooperative's reminders switch), by its priority route; only to a
 * listed staff number unless the site is production with
 * SMS_ALLOW_ANY_RECIPIENT on. Otherwise the driver reaches nobody,
 * so no code is sent and no link takes an application outside the staging
 * test-code mode, which production refuses to boot with.
 *
 * A staff account's mobile number counts only for that mode, whose codes are
 * shown on screen and never sent (TestCodes); it never widens who is texted.
 */
class ApplicantSms
{
    public function driver(): ReminderDriver
    {
        return app(DriverResolver::class)->for('sms');
    }

    /** A driver that actually delivers is set up. */
    public function reachesSomeone(): bool
    {
        return ! $this->driver()->reachesNobody();
    }

    public function permits(string $mobile): bool
    {
        return app(AllowList::class)->permits('sms', $mobile);
    }
}
