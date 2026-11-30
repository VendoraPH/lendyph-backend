<?php

/*
 * Real SMS sending through Semaphore (semaphore.co), off by default.
 *
 * Nothing leaves the server unless every gate is open (App\Services\Sms\SmsGate):
 *
 * - `SMS_DRIVER=semaphore` (read as `reminders.drivers.sms`);
 * - a non-empty `SEMAPHORE_API_KEY`, kept in the environment only: never in the
 *   database, an answer, a log line or an audit row;
 * - `SMS_LIVE_SENDING_APPROVED=true`, the owner's sign-off, off by default;
 * - the cooperative's own reminders switch (Settings → Reminders).
 *
 * With any gate closed the SMS driver is the log driver: logged, not sent. A text
 * reaches only a number on REMINDERS_ALLOW_LIST, even with every gate open and
 * REMINDERS_ALLOW_ALL_RECIPIENTS on, unless the deployment is production and
 * SMS_ALLOW_ANY_RECIPIENT is on (set on the client production sites only, never on
 * staging or the portfolio demo). Production refuses to boot with the sign-off on
 * and no key (SmsServiceProvider).
 *
 * The provider's address is fixed here, not read from the environment, and
 * redirects are never followed, so the key is only ever sent to Semaphore.
 */

return [

    'live_sending_approved' => filter_var(env('SMS_LIVE_SENDING_APPROVED', false), FILTER_VALIDATE_BOOL),

    'allow_any_recipient' => filter_var(env('SMS_ALLOW_ANY_RECIPIENT', false), FILTER_VALIDATE_BOOL),

    'semaphore' => [
        'api_key' => (string) env('SEMAPHORE_API_KEY', ''),

        // Empty sends under the account's default sender name.
        'sender_name' => (string) env('SEMAPHORE_SENDER_NAME', ''),

        'base_url' => 'https://api.semaphore.co/api/v4',

        // Seconds. A connection that never opens is retried once; a request
        // that may have reached Semaphore is never sent again.
        'connect_timeout' => 5,
        'timeout' => 15,

        // A longer text is refused before it is sent, so a mistyped template
        // can't spend a member's worth of credits on one reminder.
        'max_parts' => 6,
    ],

];
