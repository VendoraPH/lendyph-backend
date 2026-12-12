<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\ExistingLoanRegistration;
use App\Models\Fee;
use App\Services\Branches\MemberLock;
use App\Services\ExistingLoans\Registration\RegistrationRegistrar;
use App\Services\ExistingLoans\Registration\RegistrationSecurity;
use App\Services\ExistingLoans\Registration\RegistrationTransaction;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PDOException;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * Every wizard 409 carries a `code` beside its sentence, so the screen acts on
 * the code, never on the words.
 */
class RegistrationConflictCodesTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    /** @return array{message: string, code: string} */
    private function refusal(Closure $write): array
    {
        try {
            $write();
        } catch (HttpResponseException $conflict) {
            $this->assertSame(409, $conflict->getResponse()->getStatusCode());

            return $conflict->getResponse()->getData(true);
        }

        $this->fail('The write must answer 409.');
    }

    public function test_previewing_a_registered_draft_answers_already_registered(): void
    {
        $loan = $this->registered();

        $this->preview($loan->registration_id)->assertConflict()->assertExactJson([
            'message' => 'This draft is already registered as EXST-00001.',
            'code' => 'registration_already_registered',
        ]);
    }

    public function test_confirming_a_registered_draft_under_another_key_answers_already_registered(): void
    {
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $this->confirm($id)->assertCreated();

        $this->confirm($id, (string) Str::uuid())->assertConflict()->assertExactJson([
            'message' => 'This draft was already registered as loan EXST-00001.',
            'code' => 'registration_already_registered',
        ]);
    }

    public function test_balances_that_moved_since_reconciling_answer_balances_changed(): void
    {
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $this->product->update(['interest_method' => 'diminishing']);

        $this->confirm($id)->assertConflict()->assertExactJson([
            'message' => RegistrationRegistrar::BALANCES_CHANGED,
            'code' => 'registration_balances_changed',
        ]);
    }

    public function test_fees_that_moved_since_reconciling_answer_fees_changed(): void
    {
        $fee = Fee::factory()->create(['name' => 'Credit Investigation Fee', 'type' => 'fixed', 'value' => 250]);
        $id = $this->draft(fees: [['fee_id' => $fee->id, 'status' => 'deducted']]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $fee->update(['value' => 300]);

        $this->confirm($id)->assertConflict()->assertExactJson([
            'message' => RegistrationRegistrar::DEDUCTIONS_CHANGED,
            'code' => 'registration_fees_changed',
        ]);
    }

    public function test_a_member_being_moved_at_that_moment_answers_busy(): void
    {
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        $held = Cache::lock(MemberLock::key($this->member->id), 60);
        $this->assertTrue($held->get());

        try {
            $this->confirm($id)->assertConflict()->assertExactJson([
                'message' => MemberLock::BUSY,
                'code' => 'registration_busy',
            ]);
        } finally {
            $held->release();
        }

        $this->assertSame('draft', ExistingLoanRegistration::query()->findOrFail($id)->status);
    }

    public function test_deadlocks_and_raced_numbers_answer_busy_and_a_raced_loan_no_answers_loan_no_taken(): void
    {
        $deadlock = new QueryException('mysql', 'select 1', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
        $this->assertSame(
            ['message' => RegistrationRegistrar::BUSY, 'code' => 'registration_busy'],
            $this->refusal(fn () => RegistrationTransaction::run(fn () => throw $deadlock)),
        );

        $coMaker = new UniqueConstraintViolationException('mysql', 'insert into co_makers', [], new PDOException('Duplicate entry'));
        $coMaker->index = RegistrationSecurity::CO_MAKER_MEMBER_INDEX;
        $this->assertSame(
            ['message' => RegistrationRegistrar::BUSY, 'code' => 'registration_busy'],
            $this->refusal(fn () => RegistrationTransaction::run(fn () => throw $coMaker)),
        );

        $loanNo = new UniqueConstraintViolationException('mysql', 'insert into loans', [], new PDOException('Duplicate entry'));
        $loanNo->index = RegistrationTransaction::LOAN_NO_INDEX;
        $this->assertSame(
            ['message' => RegistrationRegistrar::CONFLICT, 'code' => 'registration_loan_no_taken'],
            $this->refusal(fn () => RegistrationTransaction::run(fn () => throw $loanNo)),
        );
    }

    public function test_a_member_no_longer_active_at_confirm_answers_member_changed(): void
    {
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $this->member->update(['status' => 'inactive']);

        $this->confirm($id)->assertConflict()->assertExactJson([
            'message' => RegistrationRegistrar::MEMBER_CHANGED,
            'code' => 'registration_member_changed',
        ]);
    }

    public function test_a_draft_write_after_it_was_registered_answers_not_a_draft(): void
    {
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $stale = ExistingLoanRegistration::query()->findOrFail($id);
        $this->confirm($id)->assertCreated();

        $this->assertSame(
            ['message' => RegistrationRegistrar::NO_LONGER_A_DRAFT, 'code' => 'registration_not_a_draft'],
            $this->refusal(fn () => app(RegistrationRegistrar::class)->saveStep($stale, 'fees', ['items' => []], $this->admin)),
        );
    }

    public function test_every_wizard_conflict_code_is_distinct_and_prefixed(): void
    {
        $codes = [
            RegistrationRegistrar::CODE_ALREADY_REGISTERED,
            RegistrationRegistrar::CODE_BUSY,
            RegistrationRegistrar::CODE_FEES_CHANGED,
            RegistrationRegistrar::CODE_BALANCES_CHANGED,
            RegistrationRegistrar::CODE_LOAN_NO_TAKEN,
            RegistrationRegistrar::CODE_CHANGED_WHILE_SAVING,
            RegistrationRegistrar::CODE_MEMBER_CHANGED,
            RegistrationRegistrar::CODE_NOT_A_DRAFT,
        ];

        $this->assertSame($codes, array_values(array_unique($codes)));

        foreach ($codes as $code) {
            $this->assertStringStartsWith('registration_', $code);
        }
    }
}
