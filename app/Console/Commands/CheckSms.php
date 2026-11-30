<?php

namespace App\Console\Commands;

use App\Services\Reminders\Drivers\DriverResolver;
use App\Services\Reminders\Drivers\DriverResult;
use App\Services\Reminders\Drivers\OutgoingReminder;
use App\Services\Sms\SmsGate;
use App\Support\PhilippineMobile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Reports each SMS gate and each use's switch (SmsGate), open or closed, and
 * with `--send-test=<number>` sends one test text to that number, only when
 * every gate for members' texts is open. The number must also be on the staff allow-list unless the
 * site is production with SMS_ALLOW_ANY_RECIPIENT on. The key is reported
 * only as set or missing.
 */
#[Signature('sms:check {--send-test= : A mobile number to send one test text to, only when every gate is open}')]
#[Description('Report the SMS gates and, with --send-test, send one test text when every gate is open')]
class CheckSms extends Command
{
    public const TEST_TEXT = 'Lendy SMS check: this message confirms that texts can be sent from this deployment. No reply is needed.';

    public function handle(SmsGate $gate, DriverResolver $drivers): int
    {
        $states = $gate->states();

        $this->table(['Gate', 'State'], [
            ['SMS_DRIVER=semaphore', $states['driver'] ? 'open' : 'closed (driver is '.(string) config('reminders.drivers.sms').')'],
            ['SEMAPHORE_API_KEY', $states['api_key'] ? 'open (set)' : 'closed (missing)'],
            ['SMS_LIVE_SENDING_APPROVED', $states['approved'] ? 'open' : 'closed (waiting for sign-off)'],
            ['Cooperative reminders switch (members\' texts)', $states['cooperative_switch'] ? 'open' : 'closed (off in Settings → Reminders)'],
            ['Loan origination switch (applicants\' codes)', $states['origination_switch'] ? 'open' : 'closed (LOAN_ORIGINATION_ENABLED or Online applications off)'],
        ]);

        $this->line($gate->liveSending()['label']);
        $this->line($gate->open() ? 'Members\' texts: every gate is open, texts are sent.' : 'Members\' texts: a gate is closed, texts are logged, not sent.');
        $this->line($gate->open(SmsGate::USE_APPLICANT_CODES) ? 'Applicants\' codes: every gate is open, codes are sent.' : 'Applicants\' codes: a gate is closed, no code is sent.');

        $this->line($gate->reachesAnyNumber()
            ? 'Production with SMS_ALLOW_ANY_RECIPIENT on: texts may reach any number the reminders allow.'
            : 'Texts reach only numbers on the staff allow-list (REMINDERS_ALLOW_LIST).');

        $number = $this->option('send-test');

        if ($number === null) {
            return self::SUCCESS;
        }

        $normalised = PhilippineMobile::normalise((string) $number);

        if ($normalised === null) {
            $this->error('That is not a Philippine mobile number.');

            return self::FAILURE;
        }

        if (! $gate->open()) {
            $this->error('No test text was sent: every gate for members\' texts must be open first.');

            return self::FAILURE;
        }

        $masked = PhilippineMobile::mask($normalised);
        $result = $drivers->for('sms')->send(new OutgoingReminder(
            messageId: 0,
            queueItemId: 0,
            channel: 'sms',
            recipient: $normalised,
            maskedRecipient: $masked,
            subject: null,
            body: self::TEST_TEXT,
            smsParts: 1,
            // Staff text their own number on purpose: not a member notice.
            kind: OutgoingReminder::KIND_OPTIONAL_NOTICE,
            memberConsented: true,
        ));

        Log::info('sms:check sent a test text.', ['recipient' => $masked, 'outcome' => $result->outcome, 'reason_code' => $result->reasonCode]);

        if ($result->outcome !== DriverResult::SENT) {
            $this->error("The test text to {$masked} was not sent: {$result->reason}.");

            return self::FAILURE;
        }

        $this->info("Test text sent to {$masked}: message {$result->reference}, status ".($result->providerStatus ?? 'unknown').'.');

        return self::SUCCESS;
    }
}
