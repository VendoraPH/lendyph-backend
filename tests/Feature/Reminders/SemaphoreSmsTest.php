<?php

namespace Tests\Feature\Reminders;

use App\Console\Commands\CheckSms;
use App\Models\AuditLog;
use App\Models\BorrowerNotificationPreference;
use App\Models\Loan;
use App\Models\ReminderMessage;
use App\Models\ReminderSetting;
use App\Models\ReminderTemplate;
use App\Providers\SmsServiceProvider;
use App\Services\Portal\PortalSettings;
use App\Services\Reminders\Api\DeploymentMode;
use App\Services\Reminders\Drivers\DriverResolver;
use App\Services\Reminders\Drivers\DriverResult;
use App\Services\Reminders\Drivers\LogDriver;
use App\Services\Reminders\Drivers\OutgoingReminder;
use App\Services\Reminders\ReminderDispatcher;
use App\Services\Sms\SemaphoreDriver;
use App\Services\Sms\SmsGate;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Real SMS through Semaphore, behind four gates (SmsGate): SMS_DRIVER, the key,
 * the owner's sign-off and the cooperative's switch. HTTP fakes only: nothing
 * here reaches the network (Http::preventStrayRequests()).
 */
class SemaphoreSmsTest extends TestCase
{
    use BuildsReminderLoans;

    private const KEY = 'sem-test-key-0123456789abcdef';

    private const URL = 'https://api.semaphore.co/api/v4/messages';

    /** @var list<string> */
    private array $logLines = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReminders();
        Log::listen(function (MessageLogged $event): void {
            $this->logLines[] = $event->message.' '.json_encode($event->context);
        });
    }

    /** Every gate open, live sending on, and the members' numbers on the staff allow-list. */
    private function openEveryGate(): void
    {
        config([
            'reminders.drivers.sms' => 'semaphore',
            'reminders.drivers.email' => 'log',
            'reminders.live_sending' => true,
            'reminders.allow_list' => ['09171234501', '09171234502'],
            'sms.semaphore.api_key' => self::KEY,
            'sms.semaphore.sender_name' => 'BINHS',
            'sms.live_sending_approved' => true,
        ]);
        ReminderSetting::current()->update(['enabled' => true]);
        $this->rule('Due today')->update(['channels' => ['sms']]);
    }

    private function dueTodayLoan(): Loan
    {
        $this->at('2026-09-15 07:00');
        $loan = $this->loanDue('2026-09-15');
        $this->plan();
        $this->at('2026-09-15 08:00');

        return $loan;
    }

    private function accepted(int $id = 9001, string $status = 'Queued'): array
    {
        return [['message_id' => $id, 'recipient' => '639171234501', 'status' => $status, 'network' => 'Globe']];
    }

    private function message(Loan $loan): ReminderMessage
    {
        return ReminderMessage::query()->where('loan_id', $loan->id)->where('channel', 'sms')->firstOrFail();
    }

    /** @return array<string, array{0: \Closure}> */
    public static function closedGates(): array
    {
        return [
            'driver is log' => [fn () => config(['reminders.drivers.sms' => 'log'])],
            'no key' => [fn () => config(['sms.semaphore.api_key' => '  '])],
            'no sign-off' => [fn () => config(['sms.live_sending_approved' => false])],
            'cooperative switch off' => [fn () => ReminderSetting::current()->update(['enabled' => false])],
        ];
    }

    #[DataProvider('closedGates')]
    public function test_with_any_gate_closed_the_driver_is_the_log_driver_and_nothing_is_sent(\Closure $close): void
    {
        $this->openEveryGate();
        Http::fake();
        $close();

        $this->assertInstanceOf(LogDriver::class, app(DriverResolver::class)->for('sms'));
        $this->assertFalse(app(SmsGate::class)->open());

        $this->artisan('sms:check --send-test=09171234501')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_with_the_sign_off_missing_a_reminder_is_logged_not_sent(): void
    {
        $this->openEveryGate();
        config(['sms.live_sending_approved' => false]);
        Http::fake();
        $loan = $this->dueTodayLoan();

        $this->dispatchReminders();

        Http::assertNothingSent();
        $message = $this->message($loan);
        $this->assertSame(['log', 'logged', true, 'sent'], [$message->provider, $message->provider_status, (bool) $message->test_mode, $message->status]);
    }

    public function test_live_sending_off_hands_a_reminder_to_the_log_driver_even_with_every_gate_open(): void
    {
        $this->openEveryGate();
        config(['reminders.live_sending' => false]);
        Http::fake();
        $loan = $this->dueTodayLoan();

        $this->dispatchReminders();

        Http::assertNothingSent();
        $this->assertSame(['log', true], [$this->message($loan)->provider, (bool) $this->message($loan)->test_mode]);
    }

    public function test_with_every_gate_open_a_reminder_is_sent_with_the_right_parameters_and_its_id_and_status_kept(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::response($this->accepted())]);
        $loan = $this->dueTodayLoan();

        $this->dispatchReminders();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            return $request->url() === self::URL
                && $request->method() === 'POST'
                && $request->isForm()
                && $request['apikey'] === self::KEY
                && $request['number'] === '639171234501'
                && $request['sendername'] === 'BINHS'
                && str_contains($request['message'], 'PHP ')
                && ! str_contains($request['message'], '₱')
                && ! str_contains($request->url(), self::KEY);
        });

        $message = $this->message($loan);
        $this->assertSame(['semaphore', '9001', 'queued', false, 'sent'], [$message->provider, $message->provider_reference, $message->provider_status, (bool) $message->test_mode, $message->status]);
        $this->assertSame('sent', $this->item($loan, 'Due today')->status);
    }

    public function test_an_empty_sender_name_is_left_out_so_the_account_default_is_used(): void
    {
        $this->openEveryGate();
        config(['sms.semaphore.sender_name' => '']);
        Http::fake([self::URL => Http::response($this->accepted())]);
        $this->dueTodayLoan();

        $this->dispatchReminders();

        Http::assertSent(fn (Request $request): bool => ! array_key_exists('sendername', $request->data()));
    }

    public function test_a_refused_key_fails_the_reminder_without_a_retry_or_flagging_the_member(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::response(['apikey' => ['Your apikey is invalid.']], 200)]);
        $loan = $this->dueTodayLoan();

        $this->dispatchReminders();

        $item = $this->item($loan, 'Due today');
        $this->assertSame(['failed', 'provider_key_refused'], [$item->status, $item->reason_code]);
        $this->assertSame('failed', $this->message($loan)->status);
        $this->assertNull(BorrowerNotificationPreference::query()->where('borrower_id', $loan->borrower_id)->value('mobile_invalid_at'));
        Http::assertSentCount(1);
    }

    public function test_a_401_is_a_refused_key(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::response('Unauthorized', 401)]);
        $loan = $this->dueTodayLoan();

        $this->dispatchReminders();

        $this->assertSame('provider_key_refused', $this->item($loan, 'Due today')->reason_code);
    }

    public function test_no_credits_left_is_retried_later_since_nothing_was_sent(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::response(['message' => 'Your current credit balance is not enough to send this message.'], 402)]);
        $loan = $this->dueTodayLoan();

        $this->dispatchReminders();

        $item = $this->item($loan, 'Due today');
        $this->assertSame(['queued', 'provider_no_credits'], [$item->status, $item->reason_code]);
        $this->assertNotNull($item->next_attempt_at);
    }

    public function test_an_invalid_number_is_rejected_and_the_contact_flagged(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::response(['number' => ['The number format is invalid.']], 200)]);
        $loan = $this->dueTodayLoan();

        $this->dispatchReminders();

        $item = $this->item($loan, 'Due today');
        $this->assertSame(['failed', 'invalid_number'], [$item->status, $item->reason_code]);
        $this->assertSame('rejected', $this->message($loan)->status);
    }

    public function test_a_number_that_is_not_a_philippine_mobile_is_refused_without_a_call(): void
    {
        $this->openEveryGate();
        Http::fake();

        $result = app(SemaphoreDriver::class)->send($this->outgoing('0281234567'));

        $this->assertSame([DriverResult::PERMANENT, 'invalid_number'], [$result->outcome, $result->reasonCode]);
        Http::assertNothingSent();
    }

    public function test_a_server_error_or_an_unreadable_answer_is_never_sent_again(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::sequence()->push('Bad gateway', 502)->push('<html>ok</html>', 200)]);
        $driver = app(SemaphoreDriver::class);

        $first = $driver->send($this->outgoing());
        $second = $driver->send($this->outgoing());

        $this->assertSame([DriverResult::NOT_RETRIED, 'provider_error'], [$first->outcome, $first->reasonCode]);
        $this->assertSame([DriverResult::NOT_RETRIED, 'provider_unreadable'], [$second->outcome, $second->reasonCode]);
        Http::assertSentCount(2);
    }

    public function test_a_connection_that_never_opened_is_tried_once_more_then_retried_later(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Factory::failedConnection()]);

        $result = app(SemaphoreDriver::class)->send($this->outgoing());

        $this->assertSame([DriverResult::TEMPORARY, 'provider_unreachable'], [$result->outcome, $result->reasonCode]);
        Http::assertSentCount(2);
    }

    public function test_a_connection_that_fails_once_then_works_sends_one_text(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::sequence()->pushFailedConnection()->push($this->accepted(77))]);

        $result = app(SemaphoreDriver::class)->send($this->outgoing());

        $this->assertSame([DriverResult::SENT, '77'], [$result->outcome, $result->reference]);
        Http::assertSentCount(2);
    }

    public function test_a_timeout_after_connecting_is_never_sent_again(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Factory::failedConnection('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received')]);

        $result = app(SemaphoreDriver::class)->send($this->outgoing());

        $this->assertSame([DriverResult::NOT_RETRIED, 'provider_no_answer'], [$result->outcome, $result->reasonCode]);
        Http::assertSentCount(1);
    }

    public function test_a_connect_timeout_is_tried_once_more(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Factory::failedConnection('cURL error 28: Connection timed out after 5001 milliseconds')]);

        $result = app(SemaphoreDriver::class)->send($this->outgoing());

        $this->assertSame(DriverResult::TEMPORARY, $result->outcome);
        Http::assertSentCount(2);
    }

    public function test_a_text_the_network_refused_at_once_keeps_its_id_and_is_not_resent(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::response($this->accepted(55, 'Failed'))]);

        $result = app(SemaphoreDriver::class)->send($this->outgoing());

        $this->assertSame([DriverResult::NOT_RETRIED, '55', 'failed'], [$result->outcome, $result->reference, $result->providerStatus]);
    }

    public function test_texts_semaphore_would_drop_or_that_are_too_long_are_refused_without_a_call(): void
    {
        $this->openEveryGate();
        Http::fake();
        $driver = app(SemaphoreDriver::class);

        $this->assertSame('starts_with_test', $driver->send($this->outgoing(body: 'TEST message'))->reasonCode);
        $this->assertSame('message_too_long', $driver->send($this->outgoing(body: str_repeat('a', 153 * 6 + 1)))->reasonCode);
        $this->assertSame('empty_message', $driver->send($this->outgoing(body: '  '))->reasonCode);
        Http::assertNothingSent();
    }

    public function test_outside_production_only_an_allow_listed_number_is_texted_even_with_every_recipient_allowed(): void
    {
        $this->openEveryGate();
        config(['reminders.allow_all_recipients' => true, 'reminders.allow_list' => ['09170000000']]);
        Http::fake([self::URL => Http::response($this->accepted())]);
        $loan = $this->dueTodayLoan();

        $this->app['env'] = 'staging';

        try {
            $this->dispatchReminders();
        } finally {
            $this->app['env'] = 'testing';
        }

        Http::assertNothingSent();
        $this->assertSame(['failed', 'not_on_allow_list'], [$this->item($loan, 'Due today')->status, $this->item($loan, 'Due today')->reason_code]);
    }

    public function test_in_production_with_sms_allow_any_recipient_on_any_number_the_reminders_allow_is_texted(): void
    {
        $this->openEveryGate();
        config(['reminders.allow_all_recipients' => true, 'reminders.allow_list' => [], 'sms.allow_any_recipient' => true]);
        Http::fake([self::URL => Http::response($this->accepted())]);

        $this->app['env'] = 'production';

        try {
            $result = app(SemaphoreDriver::class)->send($this->outgoing('09998887777'));
            config(['sms.allow_any_recipient' => false]);
            $withoutTheSwitch = app(SemaphoreDriver::class)->send($this->outgoing('09998887777'));
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(DriverResult::SENT, $result->outcome);
        $this->assertSame('not_on_allow_list', $withoutTheSwitch->reasonCode);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['number'] === '639998887777');
    }

    public function test_an_optional_notice_needs_the_members_consent_while_reminders_and_codes_do_not(): void
    {
        $this->openEveryGate();
        Http::fake(['https://api.semaphore.co/*' => Http::response($this->accepted())]);
        $driver = app(SemaphoreDriver::class);

        $refused = $driver->send($this->outgoing(kind: OutgoingReminder::KIND_OPTIONAL_NOTICE));
        $this->assertSame([DriverResult::NOT_RETRIED, 'no_consent'], [$refused->outcome, $refused->reasonCode]);
        Http::assertNothingSent();

        $this->assertSame(DriverResult::SENT, $driver->send($this->outgoing(kind: OutgoingReminder::KIND_OPTIONAL_NOTICE, consented: true))->outcome);
        $this->assertSame(DriverResult::SENT, $driver->send($this->outgoing(kind: OutgoingReminder::KIND_TRANSACTIONAL))->outcome);
        $this->assertSame(DriverResult::SENT, $driver->send($this->outgoing(kind: OutgoingReminder::KIND_SECURITY_CODE))->outcome);

        $urls = Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->all();
        $this->assertSame([self::URL, self::URL, 'https://api.semaphore.co/api/v4/priority'], $urls);

        // An applicant's code passes loan origination's switch, not the reminders switch.
        ReminderSetting::current()->update(['enabled' => false]);
        $this->assertSame(DriverResult::NOT_SET_UP, $driver->send($this->outgoing(kind: OutgoingReminder::KIND_TRANSACTIONAL))->outcome);
        $this->assertSame(DriverResult::NOT_SET_UP, $driver->send($this->outgoing(kind: OutgoingReminder::KIND_APPLICATION_CODE))->outcome);
    }

    public function test_production_refuses_to_boot_with_the_sign_off_on_and_no_key(): void
    {
        config(['sms.live_sending_approved' => true, 'sms.semaphore.api_key' => '']);

        try {
            $this->app['env'] = 'production';
            try {
                (new SmsServiceProvider($this->app))->boot();
                $this->fail('Production booted with the sign-off on and no key.');
            } catch (RuntimeException $e) {
                $this->assertSame(SmsGate::PRODUCTION_REFUSAL, $e->getMessage());
            }

            config(['sms.semaphore.api_key' => self::KEY]);
            (new SmsServiceProvider($this->app))->boot();

            config(['sms.live_sending_approved' => false, 'sms.semaphore.api_key' => '']);
            (new SmsServiceProvider($this->app))->boot();

            $this->app['env'] = 'staging';
            config(['sms.live_sending_approved' => true]);
            (new SmsServiceProvider($this->app))->boot();
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_the_config_defaults_keep_every_gate_closed(): void
    {
        $config = require config_path('sms.php');

        $this->assertFalse($config['live_sending_approved']);
        $this->assertSame('', $config['semaphore']['api_key']);
        $this->assertSame('https://api.semaphore.co/api/v4', $config['semaphore']['base_url']);
    }

    public function test_the_reminder_settings_show_the_live_sending_state_from_the_server(): void
    {
        config(['sms.live_sending_approved' => false]);
        $this->getJson('/api/reminders/settings')->assertOk()
            ->assertJsonPath('data.live_sending', ['state' => 'off', 'label' => 'Live sending: off (waiting for sign-off)']);

        config(['sms.live_sending_approved' => true, 'sms.semaphore.api_key' => '']);
        $this->getJson('/api/reminders/settings')->assertJsonPath('data.live_sending.label', 'Live sending: key missing');

        config(['reminders.drivers.sms' => 'semaphore', 'sms.semaphore.api_key' => self::KEY]);
        $response = $this->getJson('/api/reminders/settings')->assertJsonPath('data.live_sending.label', 'Live sending: on');
        $this->assertStringNotContainsString(self::KEY, $response->getContent());
    }

    public function test_sms_check_reports_the_gates_and_sends_one_test_text_only_when_every_gate_is_open(): void
    {
        config(['reminders.drivers.sms' => 'log']);
        $this->artisan('sms:check')
            ->expectsOutputToContain('Members\' texts: a gate is closed, texts are logged, not sent.')
            ->doesntExpectOutputToContain(self::KEY)
            ->assertSuccessful();

        $this->openEveryGate();
        Http::fake([self::URL => Http::response($this->accepted(31))]);
        $this->artisan('sms:check --send-test=09171234501')
            ->expectsOutputToContain('Members\' texts: every gate is open')
            ->expectsOutputToContain('Test text sent to 63917*****01: message 31, status queued.')
            ->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['message'] === CheckSms::TEST_TEXT);
    }

    public function test_sms_check_refuses_a_number_that_is_not_a_mobile(): void
    {
        $this->openEveryGate();
        Http::fake();

        $this->artisan('sms:check --send-test=12345')->expectsOutputToContain('not a Philippine mobile number')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_the_key_never_reaches_a_log_line_a_message_row_or_an_audit_row(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::sequence()
            ->push(['apikey' => ['Your apikey '.self::KEY.' is invalid.']], 200)
            ->push('Server error', 500)
            ->pushFailedConnection()
            ->pushFailedConnection()]);
        $driver = app(SemaphoreDriver::class);

        $driver->send($this->outgoing());
        $driver->send($this->outgoing());
        $driver->send($this->outgoing());
        $this->artisan('sms:check');

        $this->assertNotEmpty($this->logLines);
        foreach ($this->logLines as $line) {
            $this->assertStringNotContainsString(self::KEY, $line);
            $this->assertStringNotContainsString('639171234501', $line);
        }

        $this->assertSame(0, ReminderMessage::query()->where('provider_reference', 'like', '%'.self::KEY.'%')->count());
        $this->assertSame(0, AuditLog::query()->where('new_values', 'like', '%'.self::KEY.'%')->orWhere('old_values', 'like', '%'.self::KEY.'%')->count());
    }

    public function test_an_accepted_answer_that_echoes_credit_or_balance_is_sent_once(): void
    {
        $this->openEveryGate();
        $echoed = ['message_id' => 812, 'account' => 'Binhs Credit Cooperative', 'sender_name' => 'BINHS', 'message' => 'Your balance of PHP 5,000.00 is due.', 'status' => 'Pending'];
        Http::fake([self::URL => Http::sequence()->push([$echoed])->push($echoed)->push(['account' => 'Binhs Credit Cooperative', 'message' => 'balance'])]);
        $driver = app(SemaphoreDriver::class);

        $list = $driver->send($this->outgoing());
        $object = $driver->send($this->outgoing());
        $unknown = $driver->send($this->outgoing());

        $this->assertSame([DriverResult::SENT, '812', 'pending'], [$list->outcome, $list->reference, $list->providerStatus]);
        $this->assertSame([DriverResult::SENT, '812'], [$object->outcome, $object->reference]);
        $this->assertSame([DriverResult::NOT_RETRIED, true], [$unknown->outcome, $unknown->mayHaveSent]);
        Http::assertSentCount(3);
    }

    public function test_an_accepted_answer_echoing_credit_through_the_dispatcher_is_one_text(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::response([['message_id' => 5, 'account' => 'X Credit Cooperative', 'status' => 'Queued']])]);
        $loan = $this->dueTodayLoan();

        $this->dispatchReminders();
        $this->at('2026-09-15 09:00');
        $this->dispatchReminders();

        Http::assertSentCount(1);
        $this->assertSame('sent', $this->item($loan, 'Due today')->status);
    }

    public function test_a_redirect_is_never_followed_so_the_key_goes_nowhere_else(): void
    {
        $this->openEveryGate();
        Http::fake([
            self::URL => Http::response('', 307, ['Location' => 'http://elsewhere.example/collect']),
            'http://elsewhere.example/*' => Http::response($this->accepted()),
        ]);

        $result = app(SemaphoreDriver::class)->send($this->outgoing());

        $this->assertSame([DriverResult::NOT_RETRIED, 'provider_refused'], [$result->outcome, $result->reasonCode]);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'elsewhere'));
    }

    public function test_a_driver_that_reaches_someone_and_throws_is_not_sent_again(): void
    {
        $this->openEveryGate();
        $this->app->instance(SemaphoreDriver::class, new class(app(SmsGate::class)) extends SemaphoreDriver
        {
            public int $calls = 0;

            public function send(OutgoingReminder $reminder): DriverResult
            {
                $this->calls++;

                throw new RuntimeException('after the hand-over');
            }
        });
        $loan = $this->dueTodayLoan();

        $this->dispatchReminders();

        $item = $this->item($loan, 'Due today');
        $this->assertSame(['failed', 'driver_error'], [$item->status, $item->reason_code]);
        $this->assertSame(1, app(SemaphoreDriver::class)->calls);
    }

    public function test_the_deployment_reads_live_while_sms_really_sends_and_email_is_only_logged(): void
    {
        $this->openEveryGate();
        $mode = app(DeploymentMode::class);

        $this->assertFalse($mode->testMode());
        $this->assertFalse($mode->testMode('sms'));
        $this->assertTrue($mode->testMode('email'));

        config(['reminders.live_sending' => false]);
        $this->assertTrue($mode->testMode());
        $this->assertTrue($mode->testMode('sms'));
    }

    public function test_a_payment_confirmation_is_transactional_and_texted_without_the_members_consent(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::response($this->accepted())]);
        $loan = $this->dueTodayLoan();
        $this->assertNull($loan->borrower->ecomm_consent_at);
        $this->item($loan, 'Due today')->update(['template_type' => 'payment_confirmation']);

        $this->dispatchReminders();

        Http::assertSentCount(1);
        $this->assertSame(['sent', false], [$this->item($loan, 'Due today')->status, (bool) $this->message($loan)->test_mode]);
    }

    public function test_an_optional_notice_is_texted_only_to_a_member_who_consented(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::response($this->accepted())]);
        $driver = app(SemaphoreDriver::class);

        $this->assertSame('no_consent', $driver->send($this->outgoing(kind: OutgoingReminder::KIND_OPTIONAL_NOTICE))->reasonCode);
        Http::assertNothingSent();

        $this->assertSame(DriverResult::SENT, $driver->send($this->outgoing(kind: OutgoingReminder::KIND_OPTIONAL_NOTICE, consented: true))->outcome);
        Http::assertSentCount(1);
    }

    public function test_with_the_log_driver_a_payment_confirmation_is_logged_as_before_whatever_the_consent(): void
    {
        $this->openEveryGate();
        config(['sms.live_sending_approved' => false]);
        $loan = $this->dueTodayLoan();
        $this->item($loan, 'Due today')->update(['template_type' => 'payment_confirmation']);

        $this->dispatchReminders();

        $this->assertSame(['log', 'sent'], [$this->message($loan)->provider, $this->message($loan)->status]);
    }

    public function test_every_template_type_today_is_transactional_and_any_other_type_is_an_optional_notice(): void
    {
        $this->assertSame([], array_values(array_diff(ReminderTemplate::TYPES, ReminderDispatcher::TRANSACTIONAL_TYPES)));
        $this->assertSame([], array_values(array_diff(ReminderDispatcher::TRANSACTIONAL_TYPES, ReminderTemplate::TYPES)));

        foreach (ReminderTemplate::TYPES as $type) {
            $this->assertSame(OutgoingReminder::KIND_TRANSACTIONAL, ReminderDispatcher::kindFor($type), $type);
        }

        $this->assertSame(OutgoingReminder::KIND_OPTIONAL_NOTICE, ReminderDispatcher::kindFor('newsletter'));
    }

    public function test_an_error_answer_echoing_the_text_or_carrying_a_message_id_is_not_retried(): void
    {
        $this->openEveryGate();
        Http::fake([self::URL => Http::sequence()
            ->push(['message_id' => 6, 'message' => 'X Credit Cooperative: PHP 5,000.00 balance'], 400)
            ->push(['message' => 'X Credit Cooperative: your balance'], 400)
            ->push('Invalid api key.', 400)]);
        $driver = app(SemaphoreDriver::class);

        $withId = $driver->send($this->outgoing());
        $echoed = $driver->send($this->outgoing());
        $plainKey = $driver->send($this->outgoing());

        $this->assertSame([DriverResult::NOT_RETRIED, true], [$withId->outcome, $withId->mayHaveSent]);
        $this->assertSame([DriverResult::NOT_RETRIED, 'provider_refused'], [$echoed->outcome, $echoed->reasonCode]);
        $this->assertSame('provider_key_refused', $plainKey->reasonCode);
    }

    public function test_portal_otp_stays_blocked_on_production_while_texts_reach_only_staff_numbers(): void
    {
        $this->openEveryGate();
        $settings = app(PortalSettings::class);
        $this->assertNull($settings->otpBlockedReason());

        $this->app['env'] = 'production';

        try {
            $staffOnly = $settings->otpBlockedReason();
            config(['sms.allow_any_recipient' => true, 'reminders.allow_all_recipients' => false]);
            $reminderListOnly = $settings->otpBlockedReason();
            config(['reminders.allow_all_recipients' => true]);
            $anyNumber = $settings->otpBlockedReason();
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame([PortalSettings::OTP_BLOCKED, PortalSettings::OTP_BLOCKED, null], [$staffOnly, $reminderListOnly, $anyNumber]);
    }

    public function test_an_unknown_kind_needs_the_members_consent(): void
    {
        $unknown = new OutgoingReminder(1, 1, 'sms', '09171234501', '63917*****01', null, 'Hi', 1, 'typo_kind');
        $consented = new OutgoingReminder(1, 1, 'sms', '09171234501', '63917*****01', null, 'Hi', 1, 'typo_kind', true);

        $this->assertFalse($unknown->consentAllows());
        $this->assertTrue($consented->consentAllows());
    }

    private function outgoing(string $to = '09171234501', string $body = 'Hi Juan, PHP 5,000.00 is due today.', string $kind = OutgoingReminder::KIND_TRANSACTIONAL, bool $consented = false): OutgoingReminder
    {
        return new OutgoingReminder(1, 1, 'sms', $to, '63917*****01', null, $body, 1, $kind, $consented);
    }
}
