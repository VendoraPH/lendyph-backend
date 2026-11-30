<?php

namespace App\Services\LoanOrigination\Intake;

use App\Services\Reminders\AllowList;
use App\Services\Reminders\Drivers\DriverResolver;
use App\Services\Reminders\Drivers\ReminderDriver;
use App\Services\Sms\SmsGate;

/**
 * How an applicant's code is texted (origination decision 6): through the SMS
 * driver for applicants' codes, by the provider's priority route. A code
 * reaches someone only through Semaphore with the SMS gates open (the driver,
 * the key and the owner's sign-off) and loan origination switched on; the
 * reminders switch plays no part (SmsGate::USE_APPLICANT_CODES). Otherwise the
 * driver reaches nobody, so no code is sent and no link takes an application
 * outside the staging test-code mode, which production refuses to boot with.
 *
 * A code is texted only to a number on the staff allow-list
 * (REMINDERS_ALLOW_LIST), unless the site is production with
 * SMS_ALLOW_ANY_RECIPIENT on; REMINDERS_ALLOW_ALL_RECIPIENTS plays no part. A
 * staff account's number counts only for the test-code mode (TestCodes),
 * whose codes are shown on screen and never sent.
 */
class ApplicantSms
{
    public function driver(): ReminderDriver
    {
        return app(DriverResolver::class)->for('sms', SmsGate::USE_APPLICANT_CODES);
    }

    /** A driver that actually delivers is set up. */
    public function reachesSomeone(): bool
    {
        return ! $this->driver()->reachesNobody();
    }

    public function permits(string $mobile): bool
    {
        return app(SmsGate::class)->reachesAnyNumber() || app(AllowList::class)->listed('sms', $mobile);
    }
}
