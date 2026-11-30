<?php

use App\Models\OriginationOtpChallenge;
use App\Models\ReminderSetting;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Phase6\LoanOrigination\PublicIntake\PublicApplyHelpers;
use Tests\TestCase;

/*
 * An applicant's code through Semaphore: the same driver and gates as
 * reminders (SmsGate), by the priority route, to an allow-listed number
 * outside production. Test-code mode stays a staging tool. HTTP fakes only.
 */
uses(TestCase::class, PublicApplyHelpers::class);

const LO_SEM_KEY = 'sem-origination-key-0123456789';

beforeEach(function () {
    Http::preventStrayRequests();
});

function loSemOpenGates(): void
{
    config([
        'reminders.drivers.sms' => 'semaphore',
        'sms.semaphore.api_key' => LO_SEM_KEY,
        'sms.live_sending_approved' => true,
        'loan_origination_intake.otp.test_codes' => false,
    ]);
    ReminderSetting::current()->forceFill(['enabled' => true])->save();
}

it('texts the code by the priority route on a real link once every gate is open', function () {
    $link = $this->enableIntake(['is_test' => false]);
    loSemOpenGates();
    Http::fake(['https://api.semaphore.co/api/v4/priority' => Http::response([['message_id' => 4242, 'status' => 'Pending']])]);

    $this->getJson("/api/public-apply/{$link->token}")->assertJsonPath('data.otp_channels', ['sms']);
    $data = $this->requestCode($link)->assertOk()->json('data');

    expect($data['delivered'])->toBeTrue()->and($data)->not->toHaveKey('test_mode');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['number'] === '639171234567'
        && $request['apikey'] === LO_SEM_KEY
        && preg_match('/^Your loan application code is \d{6}\./', $request['message']) === 1);
    expect(OriginationOtpChallenge::query()->value('delivered'))->toBeTrue();
});

it('sends no code and opens no link while any gate is closed', function (Closure $close) {
    $link = $this->enableIntake(['is_test' => false]);
    loSemOpenGates();
    $close();
    Http::fake();

    $this->getJson("/api/public-apply/{$link->token}")->assertJsonPath('data.otp_channels', []);
    $this->requestCode($link)->assertStatus(409);
    Http::assertNothingSent();
})->with([
    'no sign-off' => [fn () => config(['sms.live_sending_approved' => false])],
    'no key' => [fn () => config(['sms.semaphore.api_key' => ''])],
    'driver is log' => [fn () => config(['reminders.drivers.sms' => 'log'])],
    'cooperative switch off' => [fn () => ReminderSetting::current()->forceFill(['enabled' => false])->save()],
]);

it('never texts a number off the allow-list outside production', function () {
    $link = $this->enableIntake(['is_test' => false]);
    loSemOpenGates();
    config(['reminders.allow_all_recipients' => true]);
    Http::fake();

    app()['env'] = 'staging';

    try {
        $data = $this->requestCode($link, '09998887777')->assertOk()->json('data');
    } finally {
        app()['env'] = 'testing';
    }

    expect($data['delivered'])->toBeFalse();
    Http::assertNothingSent();
});

it('records a code Semaphore refused as not delivered', function () {
    $link = $this->enableIntake(['is_test' => false]);
    loSemOpenGates();
    Http::fake(['https://api.semaphore.co/*' => Http::response(['number' => ['The number format is invalid.']])]);

    expect($this->requestCode($link)->assertOk()->json('data.delivered'))->toBeFalse()
        ->and(OriginationOtpChallenge::query()->value('delivered'))->toBeFalse();
});

it('keeps counting a code toward the daily cap when Semaphore may have sent it', function () {
    $link = $this->enableIntake(['is_test' => false]);
    loSemOpenGates();
    Http::fake(['https://api.semaphore.co/*' => Factory::failedConnection('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received')]);

    expect($this->requestCode($link)->assertOk()->json('data.delivered'))->toBeFalse()
        ->and(OriginationOtpChallenge::query()->value('delivered'))->toBeTrue();
    Http::assertSentCount(1);
});
