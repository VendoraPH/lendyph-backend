<?php

/**
 * The signed-in person's own password on a payment void
 * (PATCH /api/repayments/{repayment}/void).
 *
 * It is checked whenever it is sent, and required while the switch
 * `void_payment_password` is on. Five wrong tries in a minute hold that person
 * alone. The permission and the branch answer first, and the password reaches
 * no audit row, log line, exception or response.
 */

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ModuleSwitch;
use App\Models\Repayment;
use App\Models\User;
use App\Services\RepaymentService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

uses(TestCase::class, SetupLendyPH::class);

/** Under 15 characters, so a stack trace would print it whole. */
const VOIDER_PASSWORD = 'Zq7-vault-key';

beforeEach(function () {
    $this->seedAndLogin();

    $this->loan = $this->createReleasedLoan();
    $this->repayment = app(RepaymentService::class)->processRepayment(
        $this->loan->fresh(), 5000, now()->toDateString(), $this->admin,
    );

    $this->voider = paymentVoider($this->branch);
    $this->actingAs($this->voider);
});

function paymentVoider(Branch $branch, bool $mayVoid = true): User
{
    $user = User::factory()->inBranches($branch)->create(['password' => VOIDER_PASSWORD]);
    $user->assignRole('loan_officer');

    if ($mayVoid) {
        $user->givePermissionTo('payments:void');
    }

    return $user;
}

function requireVoidPassword(): void
{
    ModuleSwitch::query()->updateOrCreate(['key' => 'void_payment_password'], ['enabled' => true]);
}

/** @param  array<string, mixed>  $extra */
function tryVoid(array $extra = [], ?Repayment $repayment = null): TestResponse
{
    $repayment ??= test()->repayment;

    return test()->patchJson("/api/repayments/{$repayment->id}/void", ['void_reason' => 'Keyed twice', ...$extra]);
}

/** Everything a void would change, and the audit rows it would write. */
function voidableState(): array
{
    return [
        test()->repayment->fresh()->getAttributes(),
        test()->loan->fresh()->getAttributes(),
        test()->loan->amortizationSchedules()->orderBy('id')->get()->map->getAttributes()->all(),
        AuditLog::query()->count(),
    ];
}

it('refuses a wrong password and changes nothing', function (bool $required) {
    if ($required) {
        requireVoidPassword();
    }
    $before = voidableState();

    tryVoid(['password' => 'not-it'])
        ->assertUnprocessable()
        ->assertExactJson(['message' => 'The password is incorrect.', 'errors' => ['password' => ['The password is incorrect.']]]);

    expect(voidableState())->toEqual($before);
})->with(['switch off' => false, 'switch on' => true]);

it('voids with the right password', function (bool $required) {
    if ($required) {
        requireVoidPassword();
    }

    tryVoid(['password' => VOIDER_PASSWORD])->assertOk()->assertJsonPath('data.status', 'voided');

    expect($this->repayment->fresh())
        ->status->toBe('voided')
        ->void_reason->toBe('Keyed twice')
        ->voided_by->toBe($this->voider->id);
})->with(['switch off' => false, 'switch on' => true]);

it('refuses a void with no password while the switch is on', function (array $sent) {
    requireVoidPassword();
    $before = voidableState();

    tryVoid($sent)
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['password' => ['Enter your password to void this payment. If you already did, reload the page and try again.']]);

    expect(voidableState())->toEqual($before);
})->with(['left out' => [[]], 'null' => [['password' => null]], 'empty' => [['password' => '']]]);

it('asks for no password while the switch is off', function (array $sent) {
    tryVoid($sent)->assertOk();

    expect($this->repayment->fresh()->status)->toBe('voided');
})->with(['left out' => [[]], 'null' => [['password' => null]], 'empty' => [['password' => '']]]);

it('refuses a password made only of blanks and changes nothing', function (bool $required, string $blank) {
    if ($required) {
        requireVoidPassword();
    }
    $before = voidableState();

    tryVoid(['password' => $blank])
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['password' => ['Enter your password to void this payment. If you already did, reload the page and try again.']]);

    expect(voidableState())->toEqual($before);
})->with(['switch off' => false, 'switch on' => true])->with(['spaces' => '   ', 'a tab and a new line' => "\t\n"]);

it('refuses a password that is not text', function () {
    tryVoid(['password' => ['a' => 'b']])->assertUnprocessable()->assertJsonValidationErrors('password');

    expect($this->repayment->fresh()->status)->toBe('posted');
});

it('holds a person after five wrong tries in a minute, then lets them on', function () {
    $this->freezeTime();

    foreach (range(1, 5) as $try) {
        tryVoid(['password' => "wrong-{$try}"])->assertUnprocessable();
    }

    $this->travel(15)->seconds();
    $before = voidableState();

    foreach (['wrong-6', VOIDER_PASSWORD] as $password) {
        tryVoid(['password' => $password])
            ->assertStatus(429)
            ->assertHeader('Retry-After', 45)
            ->assertExactJson(['message' => 'Too many wrong passwords. Wait 45 seconds, then try again.', 'retry_after' => 45]);
    }
    expect(voidableState())->toEqual($before);

    $this->travel(46)->seconds();
    tryVoid(['password' => VOIDER_PASSWORD])->assertOk();
});

it('never holds another person', function () {
    foreach (range(1, 6) as $try) {
        tryVoid(['password' => 'wrong']);
    }
    tryVoid(['password' => VOIDER_PASSWORD])->assertStatus(429);

    $this->actingAs(paymentVoider($this->branch));
    tryVoid(['password' => VOIDER_PASSWORD])->assertOk();
});

it('starts the count again after a right password', function () {
    foreach (range(1, 4) as $try) {
        tryVoid(['password' => 'wrong'])->assertUnprocessable();
    }

    // The right password, refused for its missing reason only.
    tryVoid(['password' => VOIDER_PASSWORD, 'void_reason' => ''])->assertUnprocessable()->assertJsonMissingValidationErrors('password');

    foreach (range(1, 5) as $try) {
        tryVoid(['password' => 'wrong'])->assertUnprocessable();
    }
    tryVoid(['password' => 'wrong'])->assertStatus(429);
});

it('counts a blank password as a try and never as a right one', function () {
    foreach (range(1, 4) as $try) {
        tryVoid(['password' => 'wrong'])->assertUnprocessable();
    }

    // No reason either, so nothing is voided whatever the password's answer.
    tryVoid(['password' => '   ', 'void_reason' => ''])->assertUnprocessable();

    tryVoid(['password' => 'wrong'])->assertStatus(429);
    tryVoid(['password' => 'wrong'])->assertStatus(429);
});

it('counts a try before the password is checked', function () {
    $counted = [];
    Hash::shouldReceive('check')->twice()->andReturnUsing(function () use (&$counted) {
        $counted[] = RateLimiter::attempts('void-payment-password:'.$this->voider->id);

        return false;
    });

    tryVoid(['password' => 'wrong'])->assertUnprocessable();
    tryVoid(['password' => 'wrong'])->assertUnprocessable();

    expect($counted)->toBe([1, 2]);
});

it('counts no void sent without a password', function () {
    foreach (range(1, 6) as $try) {
        tryVoid(['void_reason' => ''])->assertUnprocessable()->assertJsonMissingValidationErrors('password');
    }

    tryVoid(['password' => 'wrong'])->assertUnprocessable();
    tryVoid(['password' => VOIDER_PASSWORD])->assertOk();
});

it('answers a person without the permission alike, whatever the password', function () {
    requireVoidPassword();
    $this->actingAs(paymentVoider($this->branch, mayVoid: false));

    $answers = collect(['wrong', VOIDER_PASSWORD, 'wrong', 'wrong', 'wrong', 'wrong', 'wrong', VOIDER_PASSWORD, null])
        ->map(fn (?string $password) => tryVoid(['password' => $password])->assertForbidden()->json('message'));

    expect($answers->unique())->toHaveCount(1)
        ->and($this->repayment->fresh()->status)->toBe('posted');
});

it('answers 404 for a payment in another branch, whatever the password', function () {
    requireVoidPassword();
    $this->actingAs(paymentVoider(Branch::factory()->create()));

    foreach (['wrong', VOIDER_PASSWORD, 'wrong', 'wrong', 'wrong', 'wrong', 'wrong', null] as $password) {
        tryVoid(['password' => $password])->assertNotFound();
    }
});

it("keeps today's answer for a payment that can't be voided", function () {
    requireVoidPassword();
    tryVoid(['password' => VOIDER_PASSWORD])->assertOk();

    tryVoid(['password' => VOIDER_PASSWORD])
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['repayment' => ['Only posted repayments can be voided.']]);

    Branch::query()->whereKey($this->loan->branch_id)->update(['status' => Branch::STATUS_CLOSED]);
    tryVoid(['password' => VOIDER_PASSWORD])->assertUnprocessable()->assertJsonStructure(['errors' => ['branch']]);
});

afterEach(function () {
    ini_restore('zend.exception_ignore_args');
    ini_restore('zend.exception_string_param_max_len');
});

/**
 * Every log line from here on, an exception written out with its trace and the
 * values in it. The trace is taken where the exception is made, so a test makes
 * it inside the call that fails.
 */
function captureLog(): ArrayObject
{
    ini_set('zend.exception_ignore_args', '0');
    ini_set('zend.exception_string_param_max_len', '15');

    $logged = new ArrayObject;
    Event::listen(fn (MessageLogged $event) => $logged->append($event->message.print_r(
        array_map(fn ($value) => $value instanceof Throwable ? (string) $value : $value, $event->context), true,
    )));

    return $logged;
}

it('keeps the password out of the answers, the audit rows and the log', function () {
    $logged = captureLog();

    $answers = [
        tryVoid(['password' => VOIDER_PASSWORD.'x'])->assertUnprocessable()->getContent(),
        tryVoid(['password' => VOIDER_PASSWORD])->assertOk()->getContent(),
        ...array_map(fn () => tryVoid(['password' => VOIDER_PASSWORD.'x'])->getContent(), range(1, 6)),
    ];

    $voided = AuditLog::query()->where('auditable_type', Repayment::class)->where('auditable_id', $this->repayment->id)->latest('id')->first();
    expect($voided->new_values)->toHaveKey('void_reason', 'Keyed twice')->not->toHaveKey('password')
        ->and(AuditLog::query()->get()->toJson())->not->toContain(VOIDER_PASSWORD)
        ->and(implode("\n", $answers))->not->toContain(VOIDER_PASSWORD)
        ->and(implode("\n", (array) $logged))->not->toContain(VOIDER_PASSWORD);
});

it('gives the void itself the reason and the person alone, so a failure reports no password', function () {
    $logged = captureLog();
    $this->partialMock(RepaymentService::class)
        ->shouldReceive('voidRepayment')
        ->once()
        ->withArgs(fn (...$given) => count($given) === 3 && $given[1] === 'Keyed twice' && $given[2]->is($this->voider))
        ->andReturnUsing(fn () => throw new RuntimeException('The void failed'));

    $answer = tryVoid(['password' => VOIDER_PASSWORD])->assertStatus(500)->getContent();

    expect(implode("\n", (array) $logged))->toContain('The void failed')->not->toContain(VOIDER_PASSWORD)
        ->and($answer)->not->toContain(VOIDER_PASSWORD);
});

it('reports no password when clearing the count fails', function () {
    $logged = captureLog();
    $limiter = Mockery::mock(RateLimiter::getFacadeRoot());
    $limiter->shouldReceive('clear')->once()->andReturnUsing(fn () => throw new RuntimeException('The count stayed'));
    RateLimiter::swap($limiter);

    $answer = tryVoid(['password' => VOIDER_PASSWORD])->assertStatus(500)->getContent();

    expect(implode("\n", (array) $logged))->toContain('The count stayed')->not->toContain(VOIDER_PASSWORD)
        ->and($answer)->not->toContain(VOIDER_PASSWORD);
});
